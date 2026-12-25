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

import numpy as np
from PIL import Image, ImageOps

from app.config import get_settings
from app.schemas.item import (
    BezierSegmentOut,
    BezierSubpathOut,
    DpiStatus,
    ItemAnalyzeRequest,
    ItemAnalyzeResponse,
)
from app.security import resolve_safe_path
from app.services.background.base import BackgroundRemoverStrategy
from app.services.background.flood_fill import EdgeFloodFillRemover, auto_trim_rgba
from app.services.contour.bezier_fit import (
    bezier_subpaths_to_svg_d,
    fit_closed_contour_to_bezier,
)
from app.services.contour.classifier import classify_contour_shape
from app.services.contour.extractor import extract_contours_mm
from app.services.contour.offset_bleed import (
    apply_contour_offset,
    generate_outward_bleed_rgba,
)


def _load_rgba_image(source_path: Path, max_pixels: int) -> np.ndarray:
    Image.MAX_IMAGE_PIXELS = max(max_pixels, 1_000_000)
    with Image.open(source_path) as img:
        img = ImageOps.exif_transpose(img)
        w, h = img.size
        if w * h > max_pixels:
            raise ValueError(
                f"Ảnh vượt quá giới hạn an toàn ({w}×{h} = {w * h:,} px > {max_pixels:,} px)."
            )
        rgba_img = img.convert("RGBA")
        return np.array(rgba_img, dtype=np.uint8)


def _resolve_dimensions_mm(
    req: ItemAnalyzeRequest,
    trim_w_px: int,
    trim_h_px: int,
) -> tuple[float, float, float, float]:
    """
    Tính `(artwork_w_mm, artwork_h_mm, target_cut_w_mm, target_cut_h_mm)` theo 2 chế độ:
    - `artwork_size`: kích thước nhập là phần hình in; đường bế cộng thêm `2 * offset_mm`.
    - `cut_size`: kích thước nhập là thành phẩm đường bế; hình in thu vào `width - 2 * offset_mm`.
    """
    aspect = float(trim_h_px) / max(float(trim_w_px), 1.0)
    w_in = float(req.width_mm)
    h_in = float(req.height_mm) if req.height_mm is not None else round(w_in * aspect, 3)

    if req.keep_aspect_ratio and req.height_mm is None:
        h_in = round(w_in * aspect, 3)

    if req.dimension_mode == "artwork_size":
        art_w = w_in
        art_h = h_in
        cut_w = max(1.0, art_w + 2.0 * req.offset_mm)
        cut_h = max(1.0, art_h + 2.0 * req.offset_mm)
    else:
        cut_w = w_in
        cut_h = h_in
        art_w = max(1.0, cut_w - 2.0 * req.offset_mm) if req.offset_mm > 0 else cut_w
        art_h = max(1.0, cut_h - 2.0 * req.offset_mm) if req.offset_mm > 0 else cut_h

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


def analyze_item_image(
    request: ItemAnalyzeRequest,
    *,
    bg_remover: BackgroundRemoverStrategy | None = None,
) -> ItemAnalyzeResponse:
    started = time.perf_counter()
    settings = get_settings()

    source_path = resolve_safe_path(request.source_path, must_exist=True)
    rgba = _load_rgba_image(source_path, settings.max_image_pixels)
    orig_h, orig_w = rgba.shape[:2]

    # 1. Tách nền Tầng 1 (nếu bật flood_fill) & Auto-Trim
    if request.bg_removal_mode == "flood_fill":
        remover = bg_remover or EdgeFloodFillRemover()
        processed = remover.remove(
            rgba,
            tolerance=request.bg_tolerance,
            remove_inner_holes=request.remove_inner_holes,
        )
    else:
        processed = rgba.copy()

    trimmed, _bbox = auto_trim_rgba(processed)
    trim_h, trim_w = trimmed.shape[:2]

    # 2. Kích thước chuẩn hóa & DPI
    artwork_w_mm, artwork_h_mm, target_cut_w_mm, target_cut_h_mm = _resolve_dimensions_mm(
        request,
        trim_w,
        trim_h,
    )
    effective_dpi, dpi_status, dpi_warning = _evaluate_dpi(trim_w, trim_h, artwork_w_mm, artwork_h_mm)

    # 3. Trích đường viền vector + bù PyclipperOffset + phân loại hình dạng
    raw_contours_mm = extract_contours_mm(
        trimmed[:, :, 3],
        artwork_w_mm,
        artwork_h_mm,
        include_holes=request.remove_inner_holes,
        min_area_mm2=0.5,
    )

    # Nhận diện hình dạng trên đường viền ngoài cùng (trước khi bo góc offset quá lớn)
    detected_shape = classify_contour_shape(raw_contours_mm[0]) if raw_contours_mm else "rectangle"

    offset_contours_mm = apply_contour_offset(
        raw_contours_mm,
        request.offset_mm,
        min_area_mm2=0.5,
    )

    # Dịch tọa độ đường bế về gốc dương (0, 0) để SVG & PDF/PLT đồng bộ tuyệt đối
    all_pts = np.vstack(offset_contours_mm)
    min_x = float(all_pts[:, 0].min())
    min_y = float(all_pts[:, 1].min())
    max_x = float(all_pts[:, 0].max())
    max_y = float(all_pts[:, 1].max())
    actual_cut_w_mm = round(max(1.0, max_x - min_x), 3)
    actual_cut_h_mm = round(max(1.0, max_y - min_y), 3)

    normalized_contours = [pts - np.array([min_x, min_y], dtype=np.float64) for pts in offset_contours_mm]

    # 4. Khớp Cubic Bezier thuần Python & dựng SVG path d
    bezier_subpaths = [
        fit_closed_contour_to_bezier(poly, max_error_mm=request.bezier_error_mm)
        for poly in normalized_contours
    ]
    svg_d = bezier_subpaths_to_svg_d(bezier_subpaths)
    anchor_count = sum(len(sp.segments) for sp in bezier_subpaths)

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

    # 5. Lưu PNG đã trim (lossless RGBA) & ảnh Outward Bleed (nếu bleed_mm > 0)
    processed_target = _resolve_output_path(source_path, request.output_processed_path, "_processed")
    processed_target.parent.mkdir(parents=True, exist_ok=True)
    Image.fromarray(trimmed).save(processed_target, format="PNG", compress_level=6)
    processed_rel = processed_target.relative_to(settings.allowed_base_dir).as_posix()

    bleed_rel: str | None = None
    bleed_pad_mm = 0.0
    if request.bleed_mm > 0.01:
        bleed_rgba, bleed_pad_mm = generate_outward_bleed_rgba(
            trimmed,
            artwork_w_mm,
            artwork_h_mm,
            request.bleed_mm,
        )
        bleed_target = _resolve_output_path(source_path, request.output_bleed_path, "_bleed")
        bleed_target.parent.mkdir(parents=True, exist_ok=True)
        Image.fromarray(bleed_rgba).save(bleed_target, format="PNG", compress_level=6)
        bleed_rel = bleed_target.relative_to(settings.allowed_base_dir).as_posix()

    elapsed_ms = round((time.perf_counter() - started) * 1000.0, 2)

    return ItemAnalyzeResponse(
        ok=True,
        elapsed_ms=elapsed_ms,
        original_width_px=orig_w,
        original_height_px=orig_h,
        trim_width_px=trim_w,
        trim_height_px=trim_h,
        artwork_width_mm=artwork_w_mm,
        artwork_height_mm=artwork_h_mm,
        cut_width_mm=actual_cut_w_mm if abs(request.offset_mm) > 1e-4 else target_cut_w_mm,
        cut_height_mm=actual_cut_h_mm if abs(request.offset_mm) > 1e-4 else target_cut_h_mm,
        effective_dpi=effective_dpi,
        dpi_status=dpi_status,
        dpi_warning=dpi_warning,
        detected_shape=detected_shape,  # type: ignore[arg-type]
        processed_path=processed_rel,
        print_bleed_path=bleed_rel,
        bleed_pad_mm=bleed_pad_mm,
        contour_svg_path=svg_d,
        contour_viewbox_mm={"width": actual_cut_w_mm, "height": actual_cut_h_mm},
        contour_origin_mm={"x": round(min_x, 3), "y": round(min_y, 3)},
        bezier_paths=bezier_outs,
        anchor_count=anchor_count,
    )
