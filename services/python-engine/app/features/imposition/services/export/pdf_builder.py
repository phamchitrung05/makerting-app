"""
Xuất PDF Đa Layer sản xuất (Overlay Phôi Bon + Form XObject 300 DPI + OCG Cut Layer) (`pdf_builder.py`).

Đặc tả kỹ thuật khớp 100% chuẩn xưởng Malibu Print (Task I0):
- Quy đổi chính xác `1 mm = 72 / 25.4 pt` (sai số trang & đường bế `< 0.01 mm`).
- Nếu preset có `template_pdf_path` (vd `bon-330x420-malibu.pdf`), mở trực tiếp làm nền
  để bảo toàn nguyên vẹn `Mark Layer` (4 bon đen Overprint), `Assist Layer`, `Extra Layer`, `Crease Layer`.
- Nhúng mỗi ảnh mẫu **duy nhất 1 lần** thành **PDF Form XObject (`/Subtype /Form`)** chứa Image XObject + SMask alpha,
  rồi đặt hàng chục/trăm con tem bằng lệnh `q ... cm /FmItem0 Do Q` bên trong `Layer 1` (ON) → file siêu nhẹ mà vẫn nét 300 DPI.
- Vẽ toàn bộ đường bế Cubic Bezier (`m` / `c` / `h` / `S`) vào **`Cut Layer` (OFF mặc định)** theo thứ tự Snake Path,
  hỗ trợ cả nét đen CMYK (`0 0 0 1 K`, `0.283 pt`) lẫn Spot Color `CutContour` khi cấu hình yêu cầu.
"""

from __future__ import annotations

import math
import re
import zlib
from pathlib import Path
from typing import Any

import pikepdf
from PIL import Image

from app.features.imposition.schemas.export import ExportSheetItemSpec
from app.features.imposition.schemas.layout import PlacementOut
from app.core.security import resolve_safe_path
from app.features.imposition.services.export.ai_private_builder import (
    format_ai_print_layer_name,
    get_srgb_icc_bytes,
    has_ai24_private_stream,
    patch_ai24_private_layers,
)
from app.features.imposition.services.export.cut_path_normalizer import (
    resolve_sheet_cut_direction,
    transform_and_normalize_subpath,
)
from app.features.imposition.services.export.plt_svg_builder import _fallback_rect_subpaths

MM_TO_PT = 72.0 / 25.4
PDF_MAX_RASTER_DPI = 300.0


def _create_rgb_icc_colorspace(pdf: pikepdf.Pdf, source_icc_bytes: bytes | None = None) -> pikepdf.Array:
    """Tạo không gian màu `/ICCBased` sRGB chuẩn (thay cho `/DeviceRGB` trần) để chống lệch/nhạt màu khi mở trong Illustrator & RIP."""
    icc_bytes = source_icc_bytes if source_icc_bytes else get_srgb_icc_bytes()
    icc_stream = pikepdf.Stream(
        pdf,
        zlib.compress(icc_bytes, level=6),
        N=3,
        Alternate=pikepdf.Name("/DeviceRGB"),
        Filter=pikepdf.Name("/FlateDecode"),
    )
    return pikepdf.Array([pikepdf.Name("/ICCBased"), pdf.make_indirect(icc_stream)])


def _create_image_form_xobject(
    pdf: pikepdf.Pdf,
    image_path: Path,
    draw_width_mm: float,
    draw_height_mm: float,
) -> pikepdf.Stream:
    """Nhúng ảnh RGBA/RGB 1 lần duy nhất thành Image XObject chuẩn in 300 DPI gắn ICC sRGB (+ SMask nếu có alpha)."""
    with Image.open(image_path) as raw_img:
        source_icc = raw_img.info.get("icc_profile") if raw_img.mode in {"RGB", "RGBA"} else None
        rgba = raw_img.convert("RGBA")
        # Giới hạn độ phân giải tối đa 300 DPI theo kích thước in thật -> tránh phình PDF 30-50MB từ ảnh 1000 DPI
        max_w = max(16, int(round((draw_width_mm / 25.4) * PDF_MAX_RASTER_DPI)))
        max_h = max(16, int(round((draw_height_mm / 25.4) * PDF_MAX_RASTER_DPI)))
        if rgba.width > max_w or rgba.height > max_h:
            scale = min(max_w / rgba.width, max_h / rgba.height)
            rgba = rgba.resize(
                (max(16, int(round(rgba.width * scale))), max(16, int(round(rgba.height * scale)))),
                Image.Resampling.LANCZOS,
            )
        px_w, px_h = rgba.size
        rgb_bytes = rgba.convert("RGB").tobytes()
        alpha_band = rgba.getchannel("A")
        alpha_min, _alpha_max = alpha_band.getextrema()
        has_transparency = alpha_min < 255
        alpha_bytes = alpha_band.tobytes() if has_transparency else None

    icc_cs = _create_rgb_icc_colorspace(pdf, source_icc_bytes=source_icc)

    img_stream = pikepdf.Stream(
        pdf,
        zlib.compress(rgb_bytes, level=3),
        Type=pikepdf.Name("/XObject"),
        Subtype=pikepdf.Name("/Image"),
        Width=px_w,
        Height=px_h,
        ColorSpace=icc_cs,
        BitsPerComponent=8,
        Filter=pikepdf.Name("/FlateDecode"),
    )

    if alpha_bytes is not None:
        smask_stream = pikepdf.Stream(
            pdf,
            zlib.compress(alpha_bytes, level=3),
            Type=pikepdf.Name("/XObject"),
            Subtype=pikepdf.Name("/Image"),
            Width=px_w,
            Height=px_h,
            ColorSpace=pikepdf.Name("/DeviceGray"),
            BitsPerComponent=8,
            Filter=pikepdf.Name("/FlateDecode"),
        )
        img_stream["/SMask"] = pdf.make_indirect(smask_stream)

    img_ref = pdf.make_indirect(img_stream)

    w_pt = draw_width_mm * MM_TO_PT
    h_pt = draw_height_mm * MM_TO_PT
    form_content = f"q {w_pt:.4f} 0 0 {h_pt:.4f} 0 0 cm /Img0 Do Q\n".encode("latin1")

    form_kwargs: dict[str, Any] = {
        "Type": pikepdf.Name("/XObject"),
        "Subtype": pikepdf.Name("/Form"),
        "FormType": 1,
        "Matrix": pikepdf.Array([1.0, 0.0, 0.0, 1.0, 0.0, 0.0]),
        "BBox": pikepdf.Array([0.0, 0.0, round(w_pt, 4), round(h_pt, 4)]),
        "Resources": pikepdf.Dictionary(
            XObject=pikepdf.Dictionary(Img0=img_ref),
        ),
    }
    if alpha_bytes is not None:
        form_kwargs["Group"] = pikepdf.Dictionary(
            Type=pikepdf.Name("/Group"),
            S=pikepdf.Name("/Transparency"),
            CS=icc_cs,
            I=True,
        )

    form_stream = pikepdf.Stream(pdf, form_content, **form_kwargs)
    return pdf.make_indirect(form_stream)


def _create_cutcontour_colorspace(pdf: pikepdf.Pdf, spot_name: str) -> pikepdf.Array:
    """Tạo không gian màu Spot Color (`/Separation /CutContour /DeviceCMYK ...`) magenta 100%."""
    tint_fn = pikepdf.Stream(
        pdf,
        b"{ 0 exch 0 0 }",
        FunctionType=4,
        Domain=pikepdf.Array([0, 1]),
        Range=pikepdf.Array([0, 1, 0, 1, 0, 1, 0, 1]),
    )
    return pikepdf.Array(
        [
            pikepdf.Name("/Separation"),
            pikepdf.Name(f"/{spot_name}"),
            pikepdf.Name("/DeviceCMYK"),
            pdf.make_indirect(tint_fn),
        ]
    )


def _build_print_layer_ops(
    placements: list[PlacementOut],
    form_name: str,
    draw_width_mm: float,
    draw_height_mm: float,
    sheet_height_mm: float,
) -> str:
    w_pt = draw_width_mm * MM_TO_PT
    h_pt = draw_height_mm * MM_TO_PT
    lines: list[str] = ["q"]

    for pl in placements:
        cx_pt = (pl.x_mm + pl.width_mm * 0.5) * MM_TO_PT
        cy_pdf_pt = (sheet_height_mm - (pl.y_mm + pl.height_mm * 0.5)) * MM_TO_PT
        rad = math.radians(pl.rotation_deg)
        # Xoay theo chiều kim đồng hồ trên màn hình tương đương xoay -rad trong hệ trục PDF (Y hướng lên)
        a = math.cos(rad)
        b = -math.sin(rad)
        c = math.sin(rad)
        d = math.cos(rad)
        tx = cx_pt - (a * (w_pt * 0.5) + c * (h_pt * 0.5))
        ty = cy_pdf_pt - (b * (w_pt * 0.5) + d * (h_pt * 0.5))
        lines.append(f"q {a:.6f} {b:.6f} {c:.6f} {d:.6f} {tx:.4f} {ty:.4f} cm /{form_name} Do Q")

    lines.append("Q")
    return "\n".join(lines)


def _build_cut_layer_ops(
    sheet: ExportSheetItemSpec,
    sheet_height_mm: float,
    cut_layer_config: dict[str, Any],
    use_spot_color: bool,
) -> tuple[str, int]:
    stroke_pt = float(cut_layer_config.get("stroke_width_pt") or 0.283)
    cmyk = cut_layer_config.get("stroke_cmyk") or [0, 0, 0, 1]
    if not isinstance(cmyk, list) or len(cmyk) != 4:
        cmyk = [0, 0, 0, 1]

    subpaths = sheet.bezier_paths if sheet.bezier_paths else _fallback_rect_subpaths(sheet.cut_width_mm, sheet.cut_height_mm)
    ordered = sorted(sheet.placements, key=lambda p: (p.cut_order or p.index))

    lines: list[str] = ["q", f"{stroke_pt:.3f} w"]
    if use_spot_color:
        lines.append("/CSCut CS 1 SCN")
    else:
        lines.append(f"{float(cmyk[0]):.3f} {float(cmyk[1]):.3f} {float(cmyk[2]):.3f} {float(cmyk[3]):.3f} K")

    cut_count = 0
    if sheet.cutline_style == "shared_grid" and sheet.shared_cut_lines:
        for ln in sheet.shared_cut_lines:
            lines.append(f"{ln.x1_mm * MM_TO_PT:.4f} {(sheet_height_mm - ln.y1_mm) * MM_TO_PT:.4f} m")
            lines.append(f"{ln.x2_mm * MM_TO_PT:.4f} {(sheet_height_mm - ln.y2_mm) * MM_TO_PT:.4f} l S")
            cut_count += 1
        lines.append("Q")
        return "\n".join(lines), cut_count

    target_dir = resolve_sheet_cut_direction(sheet)
    for pl in ordered:
        for sp in subpaths:
            norm = transform_and_normalize_subpath(sp, sheet.cut_width_mm, sheet.cut_height_mm, pl, target_dir=target_dir)
            if norm is None or not norm.segments:
                continue
            p0_x, p0_y = norm.start
            lines.append(f"{p0_x * MM_TO_PT:.4f} {(sheet_height_mm - p0_y) * MM_TO_PT:.4f} m")
            for _p0, (c1x, c1y), (c2x, c2y), (ex, ey) in norm.segments:
                lines.append(
                    f"{c1x * MM_TO_PT:.4f} {(sheet_height_mm - c1y) * MM_TO_PT:.4f} "
                    f"{c2x * MM_TO_PT:.4f} {(sheet_height_mm - c2y) * MM_TO_PT:.4f} "
                    f"{ex * MM_TO_PT:.4f} {(sheet_height_mm - ey) * MM_TO_PT:.4f} c"
                )
            lines.append("h S" if norm.closed else "S")
            cut_count += 1

    lines.append("Q")
    return "\n".join(lines), cut_count


def _build_synthetic_bon_marks_ops(
    sheet_width_mm: float,
    sheet_height_mm: float,
    marks: list[dict[str, Any]],
) -> str:
    effective_marks = marks or [
        {"x_mm": 9.0, "y_mm": 9.0, "diameter_mm": 5.0},
        {"x_mm": sheet_width_mm - 9.0, "y_mm": 9.0, "diameter_mm": 5.0},
        {"x_mm": 9.0, "y_mm": sheet_height_mm - 9.0, "diameter_mm": 5.0},
        {"x_mm": sheet_width_mm - 9.0, "y_mm": sheet_height_mm - 9.0, "diameter_mm": 5.0},
    ]
    k = 0.5522847498
    lines = ["q", "0 0 0 1 k"]
    for mk in effective_marks:
        cx = float(mk.get("x_mm", 9.0)) * MM_TO_PT
        cy = (sheet_height_mm - float(mk.get("y_mm", 9.0))) * MM_TO_PT
        r = float(mk.get("diameter_mm", 5.0)) * 0.5 * MM_TO_PT
        kr = r * k
        lines.extend(
            [
                f"{cx + r:.4f} {cy:.4f} m",
                f"{cx + r:.4f} {cy - kr:.4f} {cx + kr:.4f} {cy - r:.4f} {cx:.4f} {cy - r:.4f} c",
                f"{cx - kr:.4f} {cy - r:.4f} {cx - r:.4f} {cy - kr:.4f} {cx - r:.4f} {cy:.4f} c",
                f"{cx - r:.4f} {cy + kr:.4f} {cx - kr:.4f} {cy + r:.4f} {cx:.4f} {cy + r:.4f} c",
                f"{cx + kr:.4f} {cy + r:.4f} {cx + r:.4f} {cy + kr:.4f} {cx + r:.4f} {cy:.4f} c",
                "f*",
            ]
        )
    lines.append("Q")
    return "\n".join(lines)


def _create_blank_ocg_pdf(
    sheet_width_mm: float,
    sheet_height_mm: float,
    marks: list[dict[str, Any]],
) -> pikepdf.Pdf:
    """Tạo PDF gốc chuẩn 6 OCG layers (khi preset chưa upload phôi PDF bon riêng)."""
    pdf = pikepdf.Pdf.new()
    w_pt = round(sheet_width_mm * MM_TO_PT, 3)
    h_pt = round(sheet_height_mm * MM_TO_PT, 3)

    ocg_print = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name="Layer 1"))
    ocg_crease = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name="Crease Layer"))
    ocg_cut = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name="Cut Layer"))
    ocg_mark = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name="Mark Layer"))
    ocg_assist = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name="Assist Layer"))
    ocg_extra = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name="Extra Layer"))

    pdf.Root["/OCProperties"] = pikepdf.Dictionary(
        OCGs=pikepdf.Array([ocg_print, ocg_crease, ocg_cut, ocg_mark, ocg_assist, ocg_extra]),
        D=pikepdf.Dictionary(
            ON=pikepdf.Array([ocg_print, ocg_mark, ocg_extra]),
            OFF=pikepdf.Array([ocg_crease, ocg_cut, ocg_assist]),
            Order=pikepdf.Array([ocg_extra, ocg_assist, ocg_mark, ocg_cut, ocg_crease, ocg_print]),
        ),
    )

    mark_ops = _build_synthetic_bon_marks_ops(sheet_width_mm, sheet_height_mm, marks)
    content_str = (
        "/OC /MC0 BDC\nEMC\n"
        "/OC /MC1 BDC\nEMC\n"
        "/OC /MC2 BDC\nEMC\n"
        f"/OC /MC3 BDC\n{mark_ops}\nEMC\n"
        "/OC /MC4 BDC\nEMC\n"
        "/OC /MC5 BDC\nEMC\n"
    )

    page_dict = pikepdf.Dictionary(
        Type=pikepdf.Name("/Page"),
        MediaBox=pikepdf.Array([0.0, 0.0, w_pt, h_pt]),
        TrimBox=pikepdf.Array([0.0, 0.0, w_pt, h_pt]),
        Resources=pikepdf.Dictionary(
            Properties=pikepdf.Dictionary(
                MC0=ocg_print,
                MC1=ocg_crease,
                MC2=ocg_cut,
                MC3=ocg_mark,
                MC4=ocg_assist,
                MC5=ocg_extra,
            )
        ),
        Contents=pdf.make_stream(content_str.encode("latin1")),
    )
    pdf.pages.append(pikepdf.Page(page_dict))
    return pdf


def _find_mc_tag_by_layer_name(page: pikepdf.Page, target_names: set[str], default_tag: str) -> str:
    resources = page.get("/Resources", pikepdf.Dictionary())
    props = resources.get("/Properties", pikepdf.Dictionary())
    for key, obj in props.items():
        try:
            name = str(obj.get("/Name", "")).strip().lower()
        except Exception:
            name = ""
        if name in target_names:
            return str(key).lstrip("/")
    return default_tag


def strip_illustrator_private_data(pdf: pikepdf.Pdf) -> None:
    """
    Gỡ bỏ toàn bộ Private Data nhúng sẵn của Adobe Illustrator (`/PieceInfo`, `/AIPDFPrivateData*`,
    `/Thumb`, `/Metadata` XMP cũ) khỏi phôi PDF bon.

    Lý do bắt buộc: File PDF lưu từ Illustrator (bật "Preserve Illustrator Editing Capabilities")
    chứa bản sao `.ai` gốc bên trong `/PieceInfo /Illustrator`. Khi mở PDF xuất ra bằng
    Adobe Illustrator, phần mềm sẽ bỏ qua hoàn toàn nội dung PDF chuẩn (`/Contents` có hình tem
    và đường bế mới ghép) để mở lại đúng stream `.ai` rỗng chỉ có dấu bon! Gỡ `/PieceInfo` ép
    Illustrator đọc trực tiếp đồ họa PDF thật (đủ `Layer 1`, `Cut Layer`, `Mark Layer`, 4 dấu bon).
    """
    for root_key in ("/PieceInfo", "/Metadata"):
        if root_key in pdf.Root:
            del pdf.Root[root_key]

    for page in pdf.pages:
        page_obj = page.obj
        for page_key in ("/PieceInfo", "/Thumb", "/LastModified", "/Metadata"):
            if page_key in page_obj:
                del page_obj[page_key]

    pdf.docinfo["/Creator"] = "Malibu Print Imposition Engine"
    pdf.docinfo["/Producer"] = "Malibu Print Python Engine (pikepdf)"
    if "/Title" in pdf.docinfo and str(pdf.docinfo["/Title"]).strip().lower() == "bon":
        del pdf.docinfo["/Title"]


def _inject_oc_block(stream_text: str, mc_tag: str, inner_ops: str) -> str:
    pattern = re.compile(rf"(/OC\s+/{re.escape(mc_tag)}\s+BDC)(.*?)(EMC)", re.S)
    if pattern.search(stream_text):
        return pattern.sub(lambda m: f"{m.group(1)}\n{inner_ops}\n{m.group(3)}", stream_text, count=1)
    return stream_text + f"\n/OC /{mc_tag} BDC\n{inner_ops}\nEMC\n"


def _inject_oc_block_raw(stream_text: str, mc_tag: str, replacement_block: str) -> str:
    pattern = re.compile(rf"(/OC\s+/{re.escape(mc_tag)}\s+BDC)(.*?)(EMC)", re.S)
    if pattern.search(stream_text):
        return pattern.sub(lambda _m: replacement_block, stream_text, count=1)
    return stream_text + "\n" + replacement_block + "\n"


def _register_extra_print_ocg(
    pdf: pikepdf.Pdf,
    page: pikepdf.Page,
    layer_name: str,
    mc_tag: str,
) -> None:
    """Đăng ký thêm 1 PDF OCG Layer (tắt mắt mặc định) cho mẫu in thứ 2..N trên cùng 1 Artboard phôi bon."""
    ocg = pdf.make_indirect(pikepdf.Dictionary(Type=pikepdf.Name("/OCG"), Name=layer_name))
    resources = page.get("/Resources")
    if resources is None:
        resources = pikepdf.Dictionary()
        page["/Resources"] = resources
    props = resources.get("/Properties")
    if props is None:
        props = pikepdf.Dictionary()
        resources["/Properties"] = props
    props[f"/{mc_tag}"] = ocg

    oc_props = pdf.Root.get("/OCProperties")
    if oc_props is not None:
        if "/OCGs" in oc_props:
            oc_props["/OCGs"].append(ocg)
        d_cfg = oc_props.get("/D")
        if d_cfg is not None:
            if "/OFF" in d_cfg:
                d_cfg["/OFF"].append(ocg)
            else:
                d_cfg["/OFF"] = pikepdf.Array([ocg])
            if "/Order" in d_cfg:
                d_cfg["/Order"].append(ocg)


def build_production_pdf(
    sheets: list[ExportSheetItemSpec],
    sheet_width_mm: float,
    sheet_height_mm: float,
    template_pdf_path: Path | None,
    cut_layer_config: dict[str, Any],
    marks: list[dict[str, Any]],
    output_path: Path,
) -> tuple[int, int, int]:
    """
    Xuất PDF sản xuất đa Layer (tái sử dụng phôi bon chuẩn & Form XObject 300 DPI).
    - Khi có phôi Illustrator AI24 gốc (`bon-clean.pdf` / `bon-330x420-malibu.pdf`):
      giữ đúng **1 trang Artboard** (`len(pdf.pages) == 1 == len(ArtboardArray)`) để Adobe Illustrator
      luôn nạp nguyên vẹn `/PieceInfo /Illustrator` (không bị rơi về chế độ nhập PDF phẳng gộp vào 1 Layer 1!),
      đồng thời tách mỗi mẫu cùng kích thước thành **1 Print Layer riêng** (cả trong PDF OCG lẫn AI24 native)
      dùng chung `Cut Layer` và giữ nguyên 100% `Mark / Assist / Extra / Crease Layer`.
    - Khi không có phôi AI24 gốc (PDF trắng tự dựng): tách mỗi mẫu thành 1 trang PDF riêng.
    Trả về `(size_bytes, total_cut_paths, form_xobject_count)`.
    """
    if template_pdf_path is not None:
        pdf = pikepdf.open(str(template_pdf_path))
        base_page = pdf.pages[0]
        # Đọc kích thước thực từ phôi PDF bon để căn tọa độ chính xác 0.01mm
        mb = [float(v) for v in base_page.MediaBox]
        sheet_width_mm = (mb[2] - mb[0]) / MM_TO_PT
        sheet_height_mm = (mb[3] - mb[1]) / MM_TO_PT
    else:
        pdf = _create_blank_ocg_pdf(sheet_width_mm, sheet_height_mm, marks)

    try:
        use_ai24_single_artboard = (
            template_pdf_path is not None
            and len(sheets) >= 1
            and has_ai24_private_stream(pdf)
        )

        # Chỉ nhân bản nhiều trang PDF khi KHÔNG phải phôi Illustrator AI24 1 Artboard
        if len(sheets) > 1 and not use_ai24_single_artboard:
            template_copy_src = pikepdf.open(str(template_pdf_path)) if template_pdf_path else _create_blank_ocg_pdf(
                sheet_width_mm, sheet_height_mm, marks
            )
            try:
                for _ in range(len(sheets) - 1):
                    pdf.pages.append(template_copy_src.pages[0])
            finally:
                template_copy_src.close()

        requires_spot = bool(cut_layer_config.get("requires_spot_color", False))
        spot_name = str(cut_layer_config.get("spot_color_name") or "CutContour").strip() or "CutContour"
        spot_cs = _create_cutcontour_colorspace(pdf, spot_name) if requires_spot else None

        # Bộ đệm Form XObject theo `(image_path, draw_w, draw_h)` để không nhúng trùng ảnh
        form_cache: dict[tuple[str, float, float], pikepdf.Stream] = {}
        total_cut_paths = 0

        if use_ai24_single_artboard:
            page = pdf.pages[0]
            resources = page.get("/Resources")
            if resources is None:
                resources = pikepdf.Dictionary()
                page["/Resources"] = resources

            print_tag = _find_mc_tag_by_layer_name(page, {"layer 1", "print layer"}, "MC0")
            cut_tag = _find_mc_tag_by_layer_name(page, {"cut layer"}, "MC2")

            contents = page.get("/Contents")
            if contents is None:
                stream_text = ""
            elif isinstance(contents, pikepdf.Array):
                stream_text = b"\n".join(bytes(s.read_bytes()) for s in contents).decode("latin1", errors="replace")
            else:
                stream_text = bytes(contents.read_bytes()).decode("latin1", errors="replace")

            xobjects = resources.get("/XObject")
            if xobjects is None:
                xobjects = pikepdf.Dictionary()
                resources["/XObject"] = xobjects

            is_multi = len(sheets) > 1
            print_blocks: list[str] = []

            for idx, sheet in enumerate(sheets):
                layer_tag = print_tag if idx == 0 else f"MCPrint{idx + 1}"
                if is_multi:
                    layer_name = format_ai_print_layer_name(sheet.label, idx + 1)
                    if idx == 0:
                        props = resources.get("/Properties")
                        if props is not None and f"/{print_tag}" in props:
                            props[f"/{print_tag}"]["/Name"] = layer_name
                    else:
                        _register_extra_print_ocg(pdf, page, layer_name, layer_tag)

                print_ops = ""
                if sheet.image_path and sheet.image_path.strip():
                    img_abs = resolve_safe_path(sheet.image_path, must_exist=True)
                    draw_w = round(sheet.artwork_width_mm + 2.0 * sheet.bleed_pad_mm, 4)
                    draw_h = round(sheet.artwork_height_mm + 2.0 * sheet.bleed_pad_mm, 4)
                    cache_key = (str(img_abs), draw_w, draw_h)

                    if cache_key not in form_cache:
                        form_cache[cache_key] = _create_image_form_xobject(pdf, img_abs, draw_w, draw_h)

                    form_name = f"FmItem{idx}"
                    xobjects[f"/{form_name}"] = form_cache[cache_key]
                    print_ops = _build_print_layer_ops(
                        sheet.placements,
                        form_name,
                        draw_w,
                        draw_h,
                        sheet_height_mm,
                    )

                print_blocks.append(f"/OC /{layer_tag} BDC\n{print_ops}\nEMC")

            if spot_cs is not None:
                cs_dict = resources.get("/ColorSpace")
                if cs_dict is None:
                    cs_dict = pikepdf.Dictionary()
                    resources["/ColorSpace"] = cs_dict
                cs_dict["/CSCut"] = spot_cs

            cut_ops, page_cuts = _build_cut_layer_ops(sheets[0], sheet_height_mm, cut_layer_config, spot_cs is not None)
            total_cut_paths = page_cuts

            stream_text = _inject_oc_block_raw(stream_text, print_tag, "\n".join(print_blocks))
            stream_text = _inject_oc_block(stream_text, cut_tag, cut_ops)
            page["/Contents"] = pdf.make_stream(stream_text.encode("latin1"))

            ai24_patched = patch_ai24_private_layers(pdf, sheets, cut_layer_config)
            if not ai24_patched:
                strip_illustrator_private_data(pdf)
        else:
            for page_idx, sheet in enumerate(sheets):
                page = pdf.pages[page_idx]
                resources = page.get("/Resources")
                if resources is None:
                    resources = pikepdf.Dictionary()
                    page["/Resources"] = resources

                print_tag = _find_mc_tag_by_layer_name(page, {"layer 1", "print layer"}, "MC0")
                cut_tag = _find_mc_tag_by_layer_name(page, {"cut layer"}, "MC2")

                contents = page.get("/Contents")
                if contents is None:
                    stream_text = ""
                elif isinstance(contents, pikepdf.Array):
                    stream_text = b"\n".join(bytes(s.read_bytes()) for s in contents).decode("latin1", errors="replace")
                else:
                    stream_text = bytes(contents.read_bytes()).decode("latin1", errors="replace")

                print_ops = ""
                if sheet.image_path and sheet.image_path.strip():
                    img_abs = resolve_safe_path(sheet.image_path, must_exist=True)
                    draw_w = round(sheet.artwork_width_mm + 2.0 * sheet.bleed_pad_mm, 4)
                    draw_h = round(sheet.artwork_height_mm + 2.0 * sheet.bleed_pad_mm, 4)
                    cache_key = (str(img_abs), draw_w, draw_h)

                    if cache_key not in form_cache:
                        form_cache[cache_key] = _create_image_form_xobject(pdf, img_abs, draw_w, draw_h)

                    xobjects = resources.get("/XObject")
                    if xobjects is None:
                        xobjects = pikepdf.Dictionary()
                        resources["/XObject"] = xobjects

                    form_name = f"FmItem{page_idx}"
                    xobjects[f"/{form_name}"] = form_cache[cache_key]

                    print_ops = _build_print_layer_ops(
                        sheet.placements,
                        form_name,
                        draw_w,
                        draw_h,
                        sheet_height_mm,
                    )

                if spot_cs is not None:
                    cs_dict = resources.get("/ColorSpace")
                    if cs_dict is None:
                        cs_dict = pikepdf.Dictionary()
                        resources["/ColorSpace"] = cs_dict
                    cs_dict["/CSCut"] = spot_cs

                cut_ops, page_cuts = _build_cut_layer_ops(sheet, sheet_height_mm, cut_layer_config, spot_cs is not None)
                total_cut_paths += page_cuts

                if print_ops:
                    stream_text = _inject_oc_block(stream_text, print_tag, print_ops)
                stream_text = _inject_oc_block(stream_text, cut_tag, cut_ops)

                page["/Contents"] = pdf.make_stream(stream_text.encode("latin1"))

            strip_illustrator_private_data(pdf)

        output_path.parent.mkdir(parents=True, exist_ok=True)
        pdf.save(str(output_path), compress_streams=True)
        return output_path.stat().st_size, total_cut_paths, len(form_cache)
    finally:
        pdf.close()
