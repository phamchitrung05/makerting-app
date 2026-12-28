"""
Pipeline phân tích ảnh tem hoàn chỉnh cho endpoint `POST /items/analyze` (`analyzer.py`).

Luồng xử lý:
1. Đọc ảnh gốc trong path-jail (giới hạn `MAX_IMAGE_PIXELS` chống OOM, bảo toàn pixel gốc).
2. Tách nền Tầng 1 (`EdgeFloodFillRemover` — giữ 100% chi tiết trắng bên trong, khử viền) + Auto-Trim.
3. Chuẩn hóa kích thước theo 2 chế độ (`cut_size` vs `artwork_size`) & tính DPI hiệu dụng + cảnh báo.
4. Trích đường viền vector (`cv2.findContours`, lọc nhiễu `< 0.5 mm²`), bù `PyclipperOffset` (`+/0/-`),
   khớp đường cong **Cubic Bezier thuần Python (`numpy`)**, phân loại hình dạng (`Shape Classifier`).
5. Lưu ảnh PNG đã trim (lossless RGBA) và tùy chọn ảnh bù tràn lề `Outward Bleed` (`+1..2 mm`).
"""

from __future__ import annotations

import time
from pathlib import Path

import cv2
import numpy as np
from PIL import Image, ImageOps

from app.core.config import get_settings
from app.features.imposition.schemas.item import (
    BezierSegmentOut,
    BezierSubpathOut,
    DpiStatus,
    ItemAnalyzeRequest,
    ItemAnalyzeResponse,
)
from app.core.security import resolve_safe_path
from app.features.imposition.services.background.ai_rembg import AiRembgRemover, is_ai_bg_available
from app.features.imposition.services.background.base import BackgroundRemoverStrategy
from app.features.imposition.services.background.flood_fill import (
    EdgeFloodFillRemover,
    auto_trim_rgba,
    parse_hex_color,
)
from app.features.imposition.services.contour.bezier_fit import bezier_subpaths_to_svg_d, simplify_closed_polygon
from app.features.imposition.services.contour.classifier import classify_contour_shape
from app.features.imposition.services.contour.extractor import extract_contour_groups_mm
from app.features.imposition.services.contour.geometric_shapes import build_geometric_cut_subpath
from app.features.imposition.services.contour.offset_bleed import (
    apply_contour_offset_groups,
    apply_outer_color_border_rgba,
    generate_outward_bleed_rgba,
)
from app.features.imposition.services.contour.validator import (
    fit_safe_bezier_subpaths,
    validate_cutline_geometry,
)
from app.features.imposition.services.export.proof_renderer import render_proof_pngs


def _fast_save_png(arr: np.ndarray, target_path: Path) -> None:
    """Ghi PNG lossless tốc độ cao qua libpng C++ (`cv2.imencode`), an toàn đường dẫn UTF-8 trên cả Windows & Linux."""
    target_path.parent.mkdir(parents=True, exist_ok=True)
    to_encode = arr
    if arr.ndim == 3 and arr.shape[2] == 4:
        to_encode = cv2.cvtColor(arr, cv2.COLOR_RGBA2BGRA)
    elif arr.ndim == 3 and arr.shape[2] == 3:
        to_encode = cv2.cvtColor(arr, cv2.COLOR_RGB2BGR)
    ok, encoded = cv2.imencode(".png", to_encode, [cv2.IMWRITE_PNG_COMPRESSION, 1])
    if ok:
        target_path.write_bytes(encoded.tobytes())
    else:
        Image.fromarray(arr).save(target_path, format="PNG", compress_level=1)


def _load_rgba_image(
    source_path: Path,
    max_pixels: int,
    *,
    max_working_dim_px: int = 0,
) -> tuple[np.ndarray, int, int]:
    Image.MAX_IMAGE_PIXELS = max(max_pixels, 1_000_000)
    with Image.open(source_path) as img:
        img = ImageOps.exif_transpose(img)
        orig_w, orig_h = img.size
        if orig_w * orig_h > max_pixels:
            raise ValueError(
                f"Ảnh vượt quá giới hạn an toàn ({orig_w}×{orig_h} = {orig_w * orig_h:,} px > {max_pixels:,} px)."
            )
        rgba_img = img.convert("RGBA")
        if max_working_dim_px > 0 and max(orig_w, orig_h) > max_working_dim_px:
            rgba_img.thumbnail((max_working_dim_px, max_working_dim_px), Image.Resampling.LANCZOS)
        return np.array(rgba_img, dtype=np.uint8), orig_w, orig_h


def _resolve_dimensions_mm(
    req: ItemAnalyzeRequest,
    trim_w_px: int,
    trim_h_px: int,
) -> tuple[float, float, float, float]:
    """
    Tính `(artwork_w_mm, artwork_h_mm, target_cut_w_mm, target_cut_h_mm)` theo 3 chế độ:
    - `cut_size`: khóa kích thước thành phẩm đường bế; với `offset > 0`, `artwork = cut - 2 * offset`
      và giữ nguyên tỷ lệ khung hình khi chỉ truyền chiều rộng (chặn `cut <= 2 * offset` — T03).
    - `artwork_size`: khóa kích thước phần hình in; `cut = artwork + 2 * offset`.
    - `fit_box`: giới hạn trong khung `width_mm × height_mm` (co đồng tỷ lệ vừa khung sau trừ `2 * offset`).
    """
    aspect = float(trim_h_px) / max(float(trim_w_px), 1.0)
    w_in = float(req.width_mm)
    offset = float(req.offset_mm)

    if req.dimension_mode == "artwork_size":
        art_w = w_in
        art_h = float(req.height_mm) if req.height_mm is not None else (art_w * aspect)
        cut_w = art_w + 2.0 * offset
        cut_h = art_h + 2.0 * offset
        if cut_w <= 0.5 or cut_h <= 0.5:
            raise ValueError(
                f"Offset ({offset} mm) quá nhỏ so với kích thước hình ({art_w:.2f} × {art_h:.2f} mm), đường bế không hợp lệ."
            )
    elif req.dimension_mode == "fit_box":
        box_w = w_in
        box_h = float(req.height_mm) if req.height_mm is not None else w_in
        outward_pad = max(0.0, offset)
        avail_w = box_w - 2.0 * outward_pad
        avail_h = box_h - 2.0 * outward_pad
        if avail_w <= 1e-4 or avail_h <= 1e-4:
            raise ValueError(
                f"Khung giới hạn ({box_w:.2f} × {box_h:.2f} mm) phải lớn hơn 2 × offset ({2.0 * outward_pad:.2f} mm)."
            )
        scale = min(avail_w / float(trim_w_px), avail_h / float(trim_h_px))
        art_w = float(trim_w_px) * scale
        art_h = float(trim_h_px) * scale
        cut_w = art_w + 2.0 * offset
        cut_h = art_h + 2.0 * offset
        if cut_w <= 0.5 or cut_h <= 0.5:
            raise ValueError("Kích thước đường bế sau khi trừ offset âm không hợp lệ.")
    else:
        # `cut_size` (mặc định)
        if offset > 0.0:
            if w_in <= 2.0 * offset + 1e-4:
                raise ValueError(
                    f"Chiều rộng thành phẩm ({w_in:.2f} mm) phải lớn hơn 2 × offset ({2.0 * offset:.2f} mm)."
                )
            art_w = w_in - 2.0 * offset
            if req.height_mm is not None:
                h_in = float(req.height_mm)
                if h_in <= 2.0 * offset + 1e-4:
                    raise ValueError(
                        f"Chiều cao thành phẩm ({h_in:.2f} mm) phải lớn hơn 2 × offset ({2.0 * offset:.2f} mm)."
                    )
                art_h = h_in - 2.0 * offset
                cut_h = h_in
            else:
                # Giữ nguyên tỷ lệ hình thật khi chỉ truyền chiều rộng thành phẩm (T01)
                art_h = art_w * aspect
                cut_h = art_h + 2.0 * offset
            cut_w = w_in
        else:
            art_w = w_in
            art_h = float(req.height_mm) if req.height_mm is not None else (art_w * aspect)
            cut_w = art_w + 2.0 * offset
            cut_h = art_h + 2.0 * offset
            if cut_w <= 0.5 or cut_h <= 0.5:
                raise ValueError(
                    f"Offset âm ({offset} mm) quá lớn so với kích thước ({art_w:.2f} × {art_h:.2f} mm)."
                )

    return round(art_w, 3), round(art_h, 3), round(cut_w, 3), round(cut_h, 3)


def _resolve_geometric_dimensions_mm(
    req: ItemAnalyzeRequest,
    cut_shape: str,
    trim_w_px: int,
    trim_h_px: int,
) -> tuple[float, float, float, float]:
    """
    Tính `(artwork_w_mm, artwork_h_mm, cut_w_mm, cut_h_mm)` cho 3 khuôn hình học
    (`circle`, `rectangle`, `ellipse`) mà KHÔNG làm méo/kéo giãn hình in gốc:
    - Khuôn bế tuân thủ chính xác `width_mm` (và `height_mm` với `rectangle`/`ellipse`) + `offset_mm`.
    - Hình in giữ nguyên tỷ lệ khung ảnh gốc và căn đồng tâm gọn trong vùng hình in của khuôn.
    """
    aspect = float(trim_h_px) / max(float(trim_w_px), 1.0)
    w_in = float(req.width_mm)
    offset = float(req.offset_mm)

    if cut_shape == "circle":
        target_w = w_in
        target_h = w_in
    else:
        target_w = w_in
        target_h = float(req.height_mm) if req.height_mm is not None else (w_in * aspect)

    if req.dimension_mode == "artwork_size":
        inner_w = target_w
        inner_h = target_h
        cut_w = target_w + 2.0 * offset
        cut_h = target_h + 2.0 * offset
        if cut_w <= 0.5 or cut_h <= 0.5:
            raise ValueError(
                f"Offset ({offset} mm) quá nhỏ so với kích thước khuôn ({target_w:.2f} × {target_h:.2f} mm), đường bế không hợp lệ."
            )
    elif req.dimension_mode == "fit_box":
        box_w = target_w
        box_h = min(target_w, float(req.height_mm)) if (cut_shape == "circle" and req.height_mm is not None) else target_h
        if cut_shape == "circle":
            box_w = box_h = min(box_w, box_h)
        outward_pad = max(0.0, offset)
        inner_w = box_w - 2.0 * outward_pad
        inner_h = box_h - 2.0 * outward_pad
        if inner_w <= 1e-4 or inner_h <= 1e-4:
            raise ValueError(
                f"Khung giới hạn ({box_w:.2f} × {box_h:.2f} mm) phải lớn hơn 2 × offset ({2.0 * outward_pad:.2f} mm)."
            )
        cut_w = box_w if offset >= 0.0 else (box_w + 2.0 * offset)
        cut_h = box_h if offset >= 0.0 else (box_h + 2.0 * offset)
        if cut_w <= 0.5 or cut_h <= 0.5:
            raise ValueError("Kích thước đường bế sau khi trừ offset âm không hợp lệ.")
    else:
        # `cut_size`
        if offset > 0.0:
            if target_w <= 2.0 * offset + 1e-4 or target_h <= 2.0 * offset + 1e-4:
                raise ValueError(
                    f"Kích thước thành phẩm ({target_w:.2f} × {target_h:.2f} mm) phải lớn hơn 2 × offset ({2.0 * offset:.2f} mm)."
                )
            inner_w = target_w - 2.0 * offset
            inner_h = target_h - 2.0 * offset
            cut_w = target_w
            cut_h = target_h
        else:
            inner_w = target_w
            inner_h = target_h
            cut_w = target_w + 2.0 * offset
            cut_h = target_h + 2.0 * offset
            if cut_w <= 0.5 or cut_h <= 0.5:
                raise ValueError(
                    f"Offset âm ({offset} mm) quá lớn so với kích thước khuôn ({target_w:.2f} × {target_h:.2f} mm)."
                )

    if req.keep_aspect_ratio:
        scale = min(inner_w / float(max(trim_w_px, 1)), inner_h / float(max(trim_h_px, 1)))
        art_w = float(trim_w_px) * scale
        art_h = float(trim_h_px) * scale
    else:
        art_w = inner_w
        art_h = inner_h

    return round(art_w, 3), round(art_h, 3), round(cut_w, 3), round(cut_h, 3)


def _evaluate_dpi(
    trim_w_px: int,
    trim_h_px: int,
    artwork_w_mm: float,
    artwork_h_mm: float,
) -> tuple[float, DpiStatus, str | None]:
    dpi_x = float(trim_w_px) / max(artwork_w_mm / 25.4, 1e-6)
    dpi_y = float(trim_h_px) / max(artwork_h_mm / 25.4, 1e-6)
    effective = round(min(dpi_x, dpi_y), 1)

    if effective >= 250.0:
        return effective, "good", None
    if effective >= 150.0:
        return (
            effective,
            "medium",
            f"Độ phân giải trung bình ({effective:.0f} DPI); chữ siêu nhỏ có thể hơi mềm nét khi in.",
        )
    return (
        effective,
        "low",
        f"Cảnh báo vỡ nét ({effective:.0f} DPI < 150 DPI)! Nên dùng ảnh gốc nét hơn hoặc thu nhỏ kích thước in.",
    )


def _resolve_output_path(source_path: Path, explicit_path: str | None, suffix: str) -> Path:
    if explicit_path and explicit_path.strip():
        return resolve_safe_path(explicit_path, must_exist=False)
    default_target = source_path.with_name(f"{source_path.stem}{suffix}.png")
    return resolve_safe_path(default_target, must_exist=False)


def _load_mask_array(mask_path: Path, max_pixels: int) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = max(max_pixels, 1_000_000)
    with Image.open(mask_path) as img:
        w, h = img.size
        if w * h > max_pixels:
            raise ValueError(f"Mask vượt quá giới hạn an toàn ({w}×{h}).")
        return np.array(img.convert("L"), dtype=np.uint8)


def analyze_item_image(
    request: ItemAnalyzeRequest,
    *,
    bg_remover: BackgroundRemoverStrategy | None = None,
) -> ItemAnalyzeResponse:
    started = time.perf_counter()
    settings = get_settings()

    source_path = resolve_safe_path(request.source_path, must_exist=True)

    # Nhánh nhanh (Cache Mask): khi đã có sẵn `cached_mask_path` + `cached_processed_path`,
    # bỏ qua toàn bộ bước đọc ảnh gốc, tách nền Flood-Fill/AI & lưu lại `processed.png`.
    use_cache = bool(
        request.cached_mask_path
        and request.cached_mask_path.strip()
        and request.cached_processed_path
        and request.cached_processed_path.strip()
    )
    cached_mask_abs: Path | None = None
    cached_proc_abs: Path | None = None
    if use_cache:
        try:
            cached_mask_abs = resolve_safe_path(request.cached_mask_path or "", must_exist=True)
            cached_proc_abs = resolve_safe_path(request.cached_processed_path or "", must_exist=True)
        except FileNotFoundError:
            use_cache = False

    trimmed: np.ndarray | None = None
    processed_alpha_for_edge: np.ndarray | None = None

    if use_cache and cached_mask_abs is not None and cached_proc_abs is not None:
        cut_mask = _load_mask_array(cached_mask_abs, settings.max_image_pixels)
        trim_h, trim_w = cut_mask.shape[:2]
        orig_w, orig_h = trim_w, trim_h
        trim_x0, trim_y0, trim_x1, trim_y1 = 0, 0, trim_w, trim_h
        processed_rel = cached_proc_abs.relative_to(settings.allowed_base_dir).as_posix()
        mask_rel = cached_mask_abs.relative_to(settings.allowed_base_dir).as_posix()
        existing_preview = cached_proc_abs.with_name(f"{cached_proc_abs.stem}_preview.webp")
        studio_preview_rel: str | None = (
            existing_preview.relative_to(settings.allowed_base_dir).as_posix()
            if existing_preview.is_file()
            else None
        )
    else:
        max_working_dim_px = 0
        if request.max_working_dpi > 0.0:
            target_mm = max(float(request.width_mm), float(request.height_mm or request.width_mm)) + 2.0 * max(0.0, float(request.bleed_mm))
            dpi_px = int(round((target_mm / 25.4) * float(request.max_working_dpi)))
            max_working_dim_px = max(2400, dpi_px)
        rgba, orig_w, orig_h = _load_rgba_image(
            source_path,
            settings.max_image_pixels,
            max_working_dim_px=max_working_dim_px,
        )

        # 1. Tách nền Tầng 1 (`flood_fill` + Color Picker) hoặc Tầng 2 (`ai_rembg`) & Auto-Trim
        if request.bg_removal_mode == "flood_fill":
            remover = bg_remover or EdgeFloodFillRemover()
            if isinstance(remover, EdgeFloodFillRemover):
                seed_rgb = parse_hex_color(request.bg_seed_color)
                seed_pt = (
                    (float(request.bg_seed_point[0]), float(request.bg_seed_point[1]))
                    if request.bg_seed_point and len(request.bg_seed_point) == 2
                    else None
                )
                processed = remover.remove(
                    rgba,
                    tolerance=request.bg_tolerance,
                    remove_inner_holes=request.remove_inner_holes,
                    seed_color_rgb=seed_rgb,
                    seed_point_norm=seed_pt,
                )
            else:
                processed = remover.remove(
                    rgba,
                    tolerance=request.bg_tolerance,
                    remove_inner_holes=request.remove_inner_holes,
                )
        elif request.bg_removal_mode == "ai_rembg":
            if bg_remover is not None:
                processed = bg_remover.remove(
                    rgba,
                    tolerance=request.bg_tolerance,
                    remove_inner_holes=request.remove_inner_holes,
                )
            else:
                if not settings.enable_ai_bg:
                    raise ValueError(
                        "Tách nền AI đang tắt trên máy chủ (IMPOSITION_ENABLE_AI_BG=false). "
                        "Hãy dùng chế độ Flood-Fill hoặc bật tách nền AI trong cấu hình engine."
                    )
                if not is_ai_bg_available(settings):
                    raise ValueError(
                        "Chưa cài gói tách nền AI (`python-engine/requirements-ai.txt`). "
                        "Hãy cài `rembg` & `onnxruntime` rồi khởi động lại engine."
                    )
                ai_remover = AiRembgRemover(model_name=settings.ai_bg_model)
                processed = ai_remover.remove(
                    rgba,
                    tolerance=request.bg_tolerance,
                    remove_inner_holes=request.remove_inner_holes,
                )
        else:
            processed = rgba.copy()

        processed_alpha_for_edge = processed[:, :, 3]

        # Với PNG trong suốt giữ nguyên (`none`), không xóa đốm nhỏ ở bước trim để bảo toàn dấu chữ;
        # lọc theo diện tích thực mm² sẽ diễn ra chính xác ở bước `extract_contour_groups_mm`.
        min_dust_px = 0 if request.bg_removal_mode == "none" else 9
        trimmed, trim_bbox = auto_trim_rgba(processed, min_dust_px=min_dust_px)
        trim_h, trim_w = trimmed.shape[:2]
        trim_x0, trim_y0, trim_x1, trim_y1 = trim_bbox

        # 1.5. Gia viền nền đồng màu ôm sát biên dạng thật (`border_mm > 0`) trước khi dựng mask & đường bế
        if request.border_mm > 0.01 and trim_w > 0 and trim_h > 0:
            border_rgb = parse_hex_color(request.border_color) or (255, 255, 255)
            base_w_mm = max(2.0, float(request.width_mm))
            if request.border_size_mode == "keep_size":
                inner_w_mm = max(2.0, base_w_mm - 2.0 * float(request.border_mm))
                px_per_mm = float(trim_w) / inner_w_mm
            else:
                px_per_mm = float(trim_w) / base_w_mm
            border_px = min(400, max(1, int(round(float(request.border_mm) * px_per_mm))))
            bordered = apply_outer_color_border_rgba(trimmed, border_px, border_rgb)
            trimmed, _ = auto_trim_rgba(bordered, min_dust_px=0)
            trim_h, trim_w = trimmed.shape[:2]
            processed_alpha_for_edge = trimmed[:, :, 3]

        # Tách riêng alpha mềm (hình in `processed.png`) và mask nhị phân (`mask.png` cho đường bế)
        cut_mask = np.where(trimmed[:, :, 3] > 127, 255, 0).astype(np.uint8)

        processed_target = _resolve_output_path(source_path, request.output_processed_path, "_processed")
        _fast_save_png(trimmed, processed_target)
        processed_rel = processed_target.relative_to(settings.allowed_base_dir).as_posix()

        # Tạo thêm ảnh preview gọn nhẹ (<= 640px WebP, ~30–60KB) cho Artboard/Sidebar Studio
        studio_preview_target = _resolve_output_path(
            source_path,
            request.output_studio_preview_path,
            "_preview",
        )
        if not request.output_studio_preview_path:
            studio_preview_target = processed_target.with_name(f"{processed_target.stem}_preview.webp")
        studio_preview_target.parent.mkdir(parents=True, exist_ok=True)
        preview_pil = Image.fromarray(trimmed)
        if max(trim_w, trim_h) > 640:
            preview_pil.thumbnail((640, 640), Image.Resampling.LANCZOS)
        preview_pil.save(studio_preview_target, format="WEBP", quality=85, method=0)
        studio_preview_rel = studio_preview_target.relative_to(settings.allowed_base_dir).as_posix()

        mask_target = _resolve_output_path(source_path, request.output_mask_path, "_mask")
        _fast_save_png(cut_mask, mask_target)
        mask_rel = mask_target.relative_to(settings.allowed_base_dir).as_posix()

    # 2. Xác định hình dạng đường bế mục tiêu (`circle` / `rectangle` / `ellipse` vs bám viền `freeform`)
    effective_cut_shape = "freeform" if request.cut_shape in ("auto", "freeform") else request.cut_shape
    is_geometric_cut = effective_cut_shape in ("circle", "rectangle", "ellipse")

    dim_req = request
    if request.border_mm > 0.01 and request.border_size_mode == "expand":
        expanded_w = float(request.width_mm) + 2.0 * float(request.border_mm)
        expanded_h = (
            float(request.height_mm) + 2.0 * float(request.border_mm)
            if request.height_mm is not None
            else None
        )
        dim_req = request.model_copy(update={"width_mm": expanded_w, "height_mm": expanded_h})

    if is_geometric_cut:
        artwork_w_mm, artwork_h_mm, target_cut_w_mm, target_cut_h_mm = _resolve_geometric_dimensions_mm(
            dim_req,
            effective_cut_shape,
            trim_w,
            trim_h,
        )
    else:
        artwork_w_mm, artwork_h_mm, target_cut_w_mm, target_cut_h_mm = _resolve_dimensions_mm(
            dim_req,
            trim_w,
            trim_h,
        )
    mm_per_px = round(artwork_w_mm / float(max(trim_w, 1)), 6)
    effective_dpi, dpi_status, dpi_warning = _evaluate_dpi(trim_w, trim_h, artwork_w_mm, artwork_h_mm)

    # 3. Trích đường viền vector để nhận diện hình dạng gốc & dựng đường bế
    contour_groups = extract_contour_groups_mm(
        cut_mask,
        artwork_w_mm,
        artwork_h_mm,
        include_holes=False if is_geometric_cut else request.remove_inner_holes,
        min_area_mm2=request.min_island_area_mm2,
        close_gap_mm=0.0 if is_geometric_cut else request.close_gap_mm,
    )

    # Nhận diện hình dạng trên đường viền ngoài cùng lớn nhất (trước khi bo góc offset quá lớn)
    detected_shape = classify_contour_shape(contour_groups[0].outer_mm) if contour_groups else "rectangle"

    if is_geometric_cut:
        actual_cut_w_mm = round(max(0.5, target_cut_w_mm), 3)
        actual_cut_h_mm = round(max(0.5, target_cut_h_mm), 3)
        min_x = round((artwork_w_mm - actual_cut_w_mm) * 0.5, 3)
        min_y = round((artwork_h_mm - actual_cut_h_mm) * 0.5, 3)

        geo_subpath, geo_poly = build_geometric_cut_subpath(
            effective_cut_shape,
            actual_cut_w_mm,
            actual_cut_h_mm,
        )
        bezier_subpaths = [geo_subpath]
        normalized_contours = [geo_poly]
        fit_is_hole_flags = [False]
        fit_max_hausdorff = 0.0
        fit_fallback_applied = False
    else:
        offset_paths = apply_contour_offset_groups(
            contour_groups,
            request.offset_mm,
            cut_mode=request.cut_mode,
            include_holes=request.remove_inner_holes,
            min_area_mm2=request.min_island_area_mm2,
        )
        offset_contours_mm = [p.points_mm for p in offset_paths]
        is_hole_flags = [p.is_hole for p in offset_paths]

        # Dịch tọa độ đường bế về gốc dương (0, 0) để SVG & PDF/PLT đồng bộ tuyệt đối
        all_pts = np.vstack(offset_contours_mm)
        min_x = float(all_pts[:, 0].min())
        min_y = float(all_pts[:, 1].min())
        max_x = float(all_pts[:, 0].max())
        max_y = float(all_pts[:, 1].max())
        actual_cut_w_mm = round(max(0.5, max_x - min_x), 3)
        actual_cut_h_mm = round(max(0.5, max_y - min_y), 3)

        shift = np.array([min_x, min_y], dtype=np.float64)
        normalized_contours = [pts - shift for pts in offset_contours_mm]
        normalized_artwork_outers = [grp.outer_mm - shift for grp in contour_groups]

        # 4. Khớp Cubic Bezier an toàn (đo Hausdorff + chống tự cắt / ăn lẹm hình gốc) & chạy Preflight
        fit_result = fit_safe_bezier_subpaths(
            normalized_contours,
            is_hole_flags,
            max_error_mm=request.bezier_error_mm,
            offset_mm=request.offset_mm,
            artwork_polys_mm=normalized_artwork_outers,
        )
        bezier_subpaths = fit_result.subpaths
        fit_is_hole_flags = fit_result.is_hole_flags
        fit_max_hausdorff = fit_result.max_hausdorff_mm
        fit_fallback_applied = fit_result.fallback_applied

    svg_d = bezier_subpaths_to_svg_d(bezier_subpaths)
    anchor_count = sum(len(sp.segments) for sp in bezier_subpaths)
    outer_path_count = sum(1 for is_hole in fit_is_hole_flags if not is_hole)
    hole_path_count = sum(1 for is_hole in fit_is_hole_flags if is_hole)

    validation = validate_cutline_geometry(
        bezier_subpaths,
        fit_is_hole_flags,
        cut_mode=request.cut_mode,
        offset_mm=request.offset_mm,
        bleed_mm=request.bleed_mm,
        min_neck_mm=0.0 if is_geometric_cut else request.min_neck_mm,
        max_hausdorff_mm=fit_max_hausdorff,
        bezier_fallback_applied=fit_fallback_applied,
        processed_alpha=processed_alpha_for_edge,
    )

    bezier_outs = [
        BezierSubpathOut(
            start=[sp.start[0], sp.start[1]],
            segments=[
                BezierSegmentOut(
                    cp1=[seg.cp1[0], seg.cp1[1]],
                    cp2=[seg.cp2[0], seg.cp2[1]],
                    end=[seg.end[0], seg.end[1]],
                )
                for seg in sp.segments
            ],
            closed=sp.closed,
        )
        for sp in bezier_subpaths
        if sp.segments
    ]

    # 5. Ảnh Outward Bleed (trì hoãn khi `generate_bleed=False`) & 2 bản PNG duyệt khách
    bleed_rel: str | None = None
    bleed_pad_mm = 0.0
    want_bleed = bool(request.generate_bleed and request.bleed_mm > 0.01)
    want_proofs = bool(
        request.generate_proofs
        or (request.output_client_preview_path and request.output_client_preview_path.strip())
        or (request.output_tech_proof_path and request.output_tech_proof_path.strip())
    )
    if (want_bleed or want_proofs) and trimmed is None and cached_proc_abs is not None:
        trimmed, _, _ = _load_rgba_image(cached_proc_abs, settings.max_image_pixels)

    if want_bleed and trimmed is not None:
        bleed_rgba, bleed_pad_mm = generate_outward_bleed_rgba(
            trimmed,
            artwork_w_mm,
            artwork_h_mm,
            request.bleed_mm,
        )
        bleed_target = _resolve_output_path(source_path, request.output_bleed_path, "_bleed")
        _fast_save_png(bleed_rgba, bleed_target)
        bleed_rel = bleed_target.relative_to(settings.allowed_base_dir).as_posix()

    client_preview_rel: str | None = None
    tech_proof_rel: str | None = None
    if want_proofs and trimmed is not None:
        client_target = (
            _resolve_output_path(source_path, request.output_client_preview_path, "_client_preview")
            if (request.generate_proofs or request.output_client_preview_path)
            else None
        )
        tech_target = (
            _resolve_output_path(source_path, request.output_tech_proof_path, "_tech_proof")
            if (request.generate_proofs or request.output_tech_proof_path)
            else None
        )
        saved_c, saved_t = render_proof_pngs(
            trimmed,
            artwork_w_mm,
            artwork_h_mm,
            actual_cut_w_mm,
            actual_cut_h_mm,
            round(min_x, 3),
            round(min_y, 3),
            bezier_subpaths,
            offset_mm=request.offset_mm,
            effective_dpi=effective_dpi,
            client_preview_path=client_target,
            tech_proof_path=tech_target,
        )
        if saved_c and client_target is not None:
            client_preview_rel = client_target.relative_to(settings.allowed_base_dir).as_posix()
        if saved_t and tech_target is not None:
            tech_proof_rel = tech_target.relative_to(settings.allowed_base_dir).as_posix()

    # Đa giác biên ngoài tối giản phục vụ bình bài freeform đảo đầu 180°.
    # Quan trọng: khi `offset_mm < 0` (đường bế thụt VÀO TRONG hình in), vỏ va chạm vật lý để bình bài
    # PHẢI là biên ngoài của hình in (`artwork`), tuyệt đối không dùng đường bế đã thu nhỏ (tránh chồng đè hình in!).
    contour_polygon_mm: list[list[float]] | None = None
    packing_source: np.ndarray | None = None
    if not is_geometric_cut and request.offset_mm < 0.0 and contour_groups:
        if len(contour_groups) == 1:
            art_pts = contour_groups[0].outer_mm
        else:
            all_art = np.vstack([g.outer_mm for g in contour_groups]).astype(np.float32)
            art_pts = cv2.convexHull(all_art).reshape(-1, 2).astype(np.float64)
        packing_source = art_pts - np.array([float(art_pts[:, 0].min()), float(art_pts[:, 1].min())], dtype=np.float64)
    elif normalized_contours:
        if len(normalized_contours) == 1:
            packing_source = normalized_contours[0]
        else:
            all_cut = np.vstack(normalized_contours).astype(np.float32)
            cut_hull = cv2.convexHull(all_cut).reshape(-1, 2).astype(np.float64)
            packing_source = cut_hull - np.array([float(cut_hull[:, 0].min()), float(cut_hull[:, 1].min())], dtype=np.float64)

    if packing_source is not None and len(packing_source) >= 3:
        simp = simplify_closed_polygon(packing_source, epsilon=0.35)
        contour_polygon_mm = [[round(float(pt[0]), 3), round(float(pt[1]), 3)] for pt in simp]

    elapsed_ms = round((time.perf_counter() - started) * 1000.0, 2)

    return ItemAnalyzeResponse(
        ok=True,
        elapsed_ms=elapsed_ms,
        original_width_px=orig_w,
        original_height_px=orig_h,
        trim_width_px=trim_w,
        trim_height_px=trim_h,
        trim_bbox_px={
            "x": trim_x0,
            "y": trim_y0,
            "width": trim_x1 - trim_x0,
            "height": trim_y1 - trim_y0,
        },
        dimension_mode=request.dimension_mode,
        cut_shape=effective_cut_shape,  # type: ignore[arg-type]
        cut_mode=request.cut_mode,
        mm_per_px=mm_per_px,
        artwork_width_mm=artwork_w_mm,
        artwork_height_mm=artwork_h_mm,
        cut_width_mm=actual_cut_w_mm,
        cut_height_mm=actual_cut_h_mm,
        effective_dpi=effective_dpi,
        dpi_status=dpi_status,
        dpi_warning=dpi_warning,
        detected_shape=detected_shape,  # type: ignore[arg-type]
        processed_path=processed_rel,
        studio_preview_path=studio_preview_rel,
        mask_path=mask_rel,
        used_cached_mask=use_cache,
        print_bleed_path=bleed_rel,
        bleed_pad_mm=bleed_pad_mm,
        border_mm=round(float(request.border_mm), 3),
        border_color=request.border_color.upper(),
        border_size_mode=request.border_size_mode,
        client_preview_path=client_preview_rel,
        tech_proof_path=tech_proof_rel,
        contour_polygon_mm=contour_polygon_mm,
        contour_svg_path=svg_d,
        contour_viewbox_mm={"width": actual_cut_w_mm, "height": actual_cut_h_mm},
        contour_origin_mm={"x": round(min_x, 3), "y": round(min_y, 3)},
        bezier_paths=bezier_outs,
        path_count=len(bezier_outs),
        outer_path_count=outer_path_count,
        hole_path_count=hole_path_count,
        anchor_count=anchor_count,
        validation=validation,
    )
