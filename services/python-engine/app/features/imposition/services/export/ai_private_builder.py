"""
Trình hỗ trợ quản lý màu chuẩn ICC (sRGB <-> CMYK SWOP v2) và vá trực tiếp
luồng native Adobe Illustrator (`%AI24_ZStandard_Data` bên trong `/PieceInfo /Illustrator`)
cho file PDF sản xuất (`ai_private_builder.py`).

Giải quyết đồng thời 2 yêu cầu cốt lõi khi mở file PDF xuất ra bằng Adobe Illustrator:
1. **Bảo toàn nguyên vẹn toàn bộ Layer của phôi bon gốc** (`Extra Layer`, `Assist Layer`,
   `Mark Layer`, `Cut Layer`, `Crease Layer`, `Layer 1`) — vì Illustrator không tự dựng
   Layer từ PDF OCG khi thiếu `/PieceInfo /Illustrator`.
   - Ảnh tem sắc nét 300 DPI được đặt vào đúng **`Layer 1`** (`%AI5_BeginRaster` / `XI` CMYK+Alpha).
   - Toàn bộ đường bế Cubic Bezier được vẽ vào đúng **`Cut Layer`**.
   - Các layer bon (`Mark Layer`, `Assist Layer`, `Extra Layer`, `Crease Layer`) giữ nguyên 100% nguyên bản.
2. **Đúng màu, không bị nhạt/bạc màu khi mở trong Illustrator:**
   - Gắn ICC sRGB chuẩn (`/ICCBased`) cho ảnh trong PDF content stream.
   - Chuyển đổi ảnh RGB -> CMYK cho luồng Illustrator bằng **ICC Relative Colorimetric +
     Black Point Compensation** (`sRGB` -> `USWebCoatedSWOP` / `default_cmyk.icc`), tránh hoàn toàn
     lỗi nhạt màu do Illustrator tự ép đổi `DeviceRGB` không có profile sang CMYK.
"""

from __future__ import annotations

from collections import OrderedDict
import io
import math
import re
import unicodedata
from pathlib import Path
from typing import Any

import numpy as np
import pikepdf
from PIL import Image, ImageCms

from app.core.security import resolve_safe_path
from app.features.imposition.schemas.export import ExportSheetItemSpec
from app.features.imposition.services.export.cut_path_normalizer import (
    resolve_sheet_cut_direction,
    transform_and_normalize_subpath,
)
from app.features.imposition.services.export.plt_svg_builder import _fallback_rect_subpaths

try:
    import zstandard
except ImportError:  # pragma: no cover
    zstandard = None  # type: ignore[assignment]

MM_TO_PT = 72.0 / 25.4
AI24_ZSTD_PREFIX = b"%AI24_ZStandard_Data"
AI_CHUNK_SIZE = 65536
AI_MAX_RASTER_DPI = 300.0

_SRGB_PROFILE_CANDIDATES = (
    Path("/usr/share/color/icc/ghostscript/srgb.icc"),
    Path("/usr/share/color/icc/colord/sRGB.icc"),
    Path(r"C:\Windows\System32\spool\drivers\color\sRGB Color Space Profile.icm"),
)

_CMYK_PROFILE_CANDIDATES = (
    Path("/usr/share/color/icc/ghostscript/default_cmyk.icc"),
    Path("/usr/share/color/icc/colord/FOGRA39L_coated.icc"),
    Path(r"C:\Windows\System32\spool\drivers\color\USWebCoatedSWOP.icc"),
    Path(r"C:\Windows\System32\spool\drivers\color\CoatedFOGRA39.icc"),
)

_CACHED_SRGB_BYTES: bytes | None = None
_CACHED_CMYK_PATH: Path | None = None
_CMYK_PATH_CHECKED = False

# Cache LRU có giới hạn dung lượng (~36 MB) cho raster CMYK+Alpha 300 DPI để bấm xuất lại không phải convert ICC lại
_CMYKA_CACHE: OrderedDict[tuple[str, int, int, int, int], tuple[int, int, bytes, int]] = OrderedDict()
_CMYKA_CACHE_MAX_ITEMS = 6
_CMYKA_CACHE_MAX_BYTES = 36 * 1024 * 1024
_CMYKA_CACHE_BYTES = 0


def get_srgb_icc_bytes() -> bytes:
    """Trả bytes profile ICC sRGB chuẩn (ưu tiên file hệ thống, fallback profile sRGB dựng sẵn của Pillow)."""
    global _CACHED_SRGB_BYTES
    if _CACHED_SRGB_BYTES is not None:
        return _CACHED_SRGB_BYTES

    for cand in _SRGB_PROFILE_CANDIDATES:
        if cand.is_file():
            try:
                _CACHED_SRGB_BYTES = cand.read_bytes()
                return _CACHED_SRGB_BYTES
            except OSError:
                continue

    profile = ImageCms.ImageCmsProfile(ImageCms.createProfile("sRGB"))
    _CACHED_SRGB_BYTES = profile.tobytes()
    return _CACHED_SRGB_BYTES


def _find_cmyk_profile_path() -> Path | None:
    global _CACHED_CMYK_PATH, _CMYK_PATH_CHECKED
    if _CMYK_PATH_CHECKED:
        return _CACHED_CMYK_PATH

    _CMYK_PATH_CHECKED = True
    for cand in _CMYK_PROFILE_CANDIDATES:
        if cand.is_file():
            _CACHED_CMYK_PATH = cand
            return cand
    return None


def _convert_rgb_image_to_cmyk(rgb_img: Image.Image, source_icc_bytes: bytes | None = None) -> Image.Image:
    """
    Chuyển ảnh RGB sang CMYK chuẩn in ấn (Relative Colorimetric + Black Point Compensation)
    khớp profile `U.S. Web Coated (SWOP) v2` của phôi bon Illustrator để giữ màu đỏ/vàng rực chuẩn xác.
    """
    cmyk_path = _find_cmyk_profile_path()
    if cmyk_path is not None:
        try:
            src_profile = (
                ImageCms.ImageCmsProfile(io.BytesIO(source_icc_bytes))
                if source_icc_bytes
                else ImageCms.ImageCmsProfile(io.BytesIO(get_srgb_icc_bytes()))
            )
            dst_profile = ImageCms.getOpenProfile(str(cmyk_path))
            flags = getattr(ImageCms.Flags, "BLACKPOINTCOMPENSATION", 0)
            transform = ImageCms.buildTransform(
                src_profile,
                dst_profile,
                "RGB",
                "CMYK",
                renderingIntent=1,  # Relative Colorimetric
                flags=flags,
            )
            return ImageCms.applyTransform(rgb_img, transform)
        except Exception:
            pass

    # Fallback toán học sạch (giảm thiểu K thừa trên màu bão hòa cao) nếu máy thiếu profile ICC CMYK
    arr = np.asarray(rgb_img, dtype=np.float32) / 255.0
    k = 1.0 - arr.max(axis=2)
    denom = np.where(1.0 - k > 1e-6, 1.0 - k, 1.0)
    c = np.where(1.0 - k > 1e-6, (1.0 - arr[:, :, 0] - k) / denom, 0.0)
    m = np.where(1.0 - k > 1e-6, (1.0 - arr[:, :, 1] - k) / denom, 0.0)
    y = np.where(1.0 - k > 1e-6, (1.0 - arr[:, :, 2] - k) / denom, 0.0)
    cmyk_arr = np.round(np.stack([c, m, y, k], axis=2) * 255.0).clip(0, 255).astype(np.uint8)
    return Image.fromarray(cmyk_arr)


def _prepare_ai_cmyka_raster(
    image_path: Path,
    draw_width_mm: float,
    draw_height_mm: float,
) -> tuple[int, int, bytes, int]:
    """
    Chuẩn bị 1 lần duy nhất dữ liệu raster CMYK + Alpha cho Adobe Illustrator (`XI`).

    Giới hạn độ phân giải tối đa 300 DPI ở kích thước thật (không giảm nét in, nhưng tránh phình RAM),
    lưu cache LRU theo `(path, mtime_ns, size, max_w, max_h)` cho các lần xuất lại,
    và đóng gói đúng thứ tự Illustrator 31.0:
      `interleaved CMYK (W * H * 4 bytes)` + `alpha plane (W * H bytes, 255 = đục, 0 = trong suốt)`.
    """
    global _CMYKA_CACHE_BYTES
    max_w = max(16, int(round((draw_width_mm / 25.4) * AI_MAX_RASTER_DPI)))
    max_h = max(16, int(round((draw_height_mm / 25.4) * AI_MAX_RASTER_DPI)))

    st = image_path.stat()
    cache_key = (str(image_path), st.st_mtime_ns, st.st_size, max_w, max_h)
    cached = _CMYKA_CACHE.get(cache_key)
    if cached is not None:
        _CMYKA_CACHE.move_to_end(cache_key)
        return cached

    with Image.open(image_path) as raw_img:
        source_icc = raw_img.info.get("icc_profile")
        rgba = raw_img.convert("RGBA")
        if rgba.width > max_w or rgba.height > max_h:
            scale = min(max_w / rgba.width, max_h / rgba.height)
            new_w = max(16, int(round(rgba.width * scale)))
            new_h = max(16, int(round(rgba.height * scale)))
            rgba = rgba.resize((new_w, new_h), Image.Resampling.LANCZOS)

        px_w, px_h = rgba.size
        alpha_band = rgba.getchannel("A")
        rgb_img = rgba.convert("RGB")

    cmyk_img = _convert_rgb_image_to_cmyk(rgb_img, source_icc_bytes=source_icc)
    payload = cmyk_img.tobytes() + alpha_band.tobytes()

    # Illustrator 31.0 `%%BeginData` đếm W*H*4 + len("XI\r\n") = W*H*4 + 4
    begin_data_count = px_w * px_h * 4 + 4
    result = (px_w, px_h, payload, begin_data_count)

    payload_len = len(payload)
    if payload_len <= 16 * 1024 * 1024:
        while _CMYKA_CACHE and (
            len(_CMYKA_CACHE) >= _CMYKA_CACHE_MAX_ITEMS
            or (_CMYKA_CACHE_BYTES + payload_len) > _CMYKA_CACHE_MAX_BYTES
        ):
            _, evicted = _CMYKA_CACHE.popitem(last=False)
            _CMYKA_CACHE_BYTES = max(0, _CMYKA_CACHE_BYTES - len(evicted[2]))
        _CMYKA_CACHE[cache_key] = result
        _CMYKA_CACHE_BYTES += payload_len

    return result


def _build_ai_raster_matrix(
    px_w: int,
    px_h: int,
    draw_width_mm: float,
    draw_height_mm: float,
    x_mm: float,
    y_mm: float,
    width_mm: float,
    height_mm: float,
    rotation_deg: float,
) -> tuple[float, float, float, float, float, float]:
    """
    Tính ma trận biến đổi `[a b c d tx ty]` cho toán tử raster Illustrator (`Xh` / `XI`).

    Hệ tọa độ cục bộ của `XI` trong Adobe Illustrator có:
    - `u ∈ [0..px_w]` (trái → phải), `v ∈ [0..-px_h]` (hàng đầu = 0, hàng cuối = -px_h),
      nên tâm ảnh cục bộ là `(px_w / 2, -px_h / 2)` và ảnh đứng thẳng (0°) có `a = +sx, d = +sy` (`det > 0`).
    - Xoay thuận chiều kim đồng hồ `rotation_deg` trên màn hình tương ứng xoay `-rad` trong hệ Y hướng lên
      của Artboard Illustrator `(0..sheet_w_pt, 0..-sheet_h_pt)`.
    """
    w_pt = draw_width_mm * MM_TO_PT
    h_pt = draw_height_mm * MM_TO_PT
    cx_pt = (x_mm + width_mm * 0.5) * MM_TO_PT
    cy_ai = -(y_mm + height_mm * 0.5) * MM_TO_PT

    rad = math.radians(rotation_deg)
    cos_r = math.cos(rad)
    sin_r = math.sin(rad)

    sx = w_pt / float(px_w)
    sy = h_pt / float(px_h)

    a = sx * cos_r
    b = -sx * sin_r
    c = sy * sin_r
    d = sy * cos_r
    tx = cx_pt - (a * (px_w * 0.5) + c * (-px_h * 0.5))
    ty = cy_ai - (b * (px_w * 0.5) + d * (-px_h * 0.5))
    return a, b, c, d, tx, ty


def _build_ai_cut_layer_bytes(
    sheet: ExportSheetItemSpec,
    cut_layer_config: dict[str, Any],
) -> bytes:
    """Dựng các đường Cubic Bezier cắt bế đúng cú pháp Illustrator (`m`, `c`, `s`/`S`) vào `Cut Layer`."""
    stroke_pt = float(cut_layer_config.get("stroke_width_pt") or 0.283)
    requires_spot = bool(cut_layer_config.get("requires_spot_color", False))
    cmyk = cut_layer_config.get("stroke_cmyk") or ([0, 1, 0, 0] if requires_spot else [0, 0, 0, 1])
    if not isinstance(cmyk, list) or len(cmyk) != 4:
        cmyk = [0, 0, 0, 1]

    subpaths = (
        sheet.bezier_paths
        if sheet.bezier_paths
        else _fallback_rect_subpaths(sheet.cut_width_mm, sheet.cut_height_mm)
    )
    ordered = sorted(sheet.placements, key=lambda p: (p.cut_order or p.index))

    lines: list[str] = [
        "0 A",
        "0 R",
        f"{float(cmyk[0]):.3f} {float(cmyk[1]):.3f} {float(cmyk[2]):.3f} {float(cmyk[3]):.3f} K",
        "0 1 0 0 0 Xy",
        f"0 J 0 j {stroke_pt:.3f} w 10 M []0 d",
        "1 XR",
    ]

    if sheet.cutline_style == "shared_grid" and sheet.shared_cut_lines:
        for ln in sheet.shared_cut_lines:
            lines.append(f"{ln.x1_mm * MM_TO_PT:.4f} {-ln.y1_mm * MM_TO_PT:.4f} m")
            lines.append(f"{ln.x2_mm * MM_TO_PT:.4f} {-ln.y2_mm * MM_TO_PT:.4f} L")
            lines.append("S")
        return ("\r\n".join(lines) + "\r\n").encode("latin1")

    target_dir = resolve_sheet_cut_direction(sheet)
    for pl in ordered:
        for sp in subpaths:
            norm = transform_and_normalize_subpath(sp, sheet.cut_width_mm, sheet.cut_height_mm, pl, target_dir=target_dir)
            if norm is None or not norm.segments:
                continue
            p0_x, p0_y = norm.start
            lines.append(f"{p0_x * MM_TO_PT:.4f} {-p0_y * MM_TO_PT:.4f} m")
            for _p0, (c1x, c1y), (c2x, c2y), (ex, ey) in norm.segments:
                lines.append(
                    f"{c1x * MM_TO_PT:.4f} {-c1y * MM_TO_PT:.4f} "
                    f"{c2x * MM_TO_PT:.4f} {-c2y * MM_TO_PT:.4f} "
                    f"{ex * MM_TO_PT:.4f} {-ey * MM_TO_PT:.4f} c"
                )
            lines.append("s" if norm.closed else "S")

    return ("\r\n".join(lines) + "\r\n").encode("latin1")


def _find_layer_body_span(raw_ai: bytes, layer_names: set[str]) -> tuple[int, int] | None:
    """
    Tìm khoảng byte `(body_start, body_end)` bên trong 1 khối `%AI5_BeginLayer ... LB\r\n%AI5_EndLayer--`
    khớp tên layer (không phân biệt hoa thường), nằm ngay sau `0 Xw\r\n` và trước `LB\r\n`.
    """
    pattern = re.compile(rb"%AI5_BeginLayer\r?\n.*?%AI5_EndLayer--", re.S)
    for match in pattern.finditer(raw_ai):
        block = match.group(0)
        ln_match = re.search(rb"\(([^)]+)\)\s+Ln\r?\n", block)
        if not ln_match:
            continue
        name = ln_match.group(1).decode("latin1", errors="replace").strip().lower()
        if name not in layer_names:
            continue

        xw_match = re.search(rb"0\s+Xw\r?\n", block)
        lb_match = re.search(rb"\r?\nLB\r?\n%AI5_EndLayer--$", block)
        if not xw_match or not lb_match:
            continue

        body_start = match.start() + xw_match.end()
        body_end = match.start() + lb_match.start() + (2 if block[lb_match.start():lb_match.start() + 2] == b"\r\n" else 1)
        return body_start, body_end

    return None


def _extract_ai24_stream(page: pikepdf.Page) -> bytes | None:
    """Đọc và giải nén luồng `%AI24_ZStandard_Data` từ `/PieceInfo /Illustrator /Private` nếu có."""
    if zstandard is None:
        return None

    page_obj = page.obj
    piece_info = page_obj.get("/PieceInfo")
    if not piece_info or "/Illustrator" not in piece_info:
        return None
    ill = piece_info["/Illustrator"]
    private = ill.get("/Private")
    if not private or "/NumBlock" not in private:
        return None

    num_blocks = int(private["/NumBlock"])
    if num_blocks < 1:
        return None

    chunks: list[bytes] = []
    for idx in range(1, num_blocks + 1):
        key = f"/AIPDFPrivateData{idx}"
        if key not in private:
            return None
        chunks.append(bytes(private[key].read_bytes()))

    joined = b"".join(chunks)
    if not joined.startswith(AI24_ZSTD_PREFIX):
        return None

    dctx = zstandard.ZstdDecompressor()
    with dctx.stream_reader(io.BytesIO(joined[len(AI24_ZSTD_PREFIX):])) as reader:
        return reader.read()


def _write_ai24_chunks(pdf: pikepdf.Pdf, page: pikepdf.Page, compressed_payload: bytes) -> None:
    """Ghi lại toàn bộ `/AIPDFPrivateData1..N` và cập nhật `/NumBlock`, `/AIMetaData`."""
    private = page.obj["/PieceInfo"]["/Illustrator"]["/Private"]
    old_num = int(private.get("/NumBlock", 0))
    for idx in range(1, old_num + 1):
        old_key = f"/AIPDFPrivateData{idx}"
        if old_key in private:
            del private[old_key]

    full_blob = AI24_ZSTD_PREFIX + compressed_payload
    num_blocks = max(1, (len(full_blob) + AI_CHUNK_SIZE - 1) // AI_CHUNK_SIZE)
    for idx in range(num_blocks):
        chunk = full_blob[idx * AI_CHUNK_SIZE : (idx + 1) * AI_CHUNK_SIZE]
        stream = pikepdf.Stream(pdf, chunk)
        private[f"/AIPDFPrivateData{idx + 1}"] = pdf.make_indirect(stream)

    private["/NumBlock"] = num_blocks

    # Cập nhật DocumentProcessColors trong /AIMetaData cho đồng bộ 4 kênh CMYK
    if "/AIMetaData" in private:
        meta_bytes = bytes(private["/AIMetaData"].read_bytes())
        meta_bytes = re.sub(
            rb"%%DocumentProcessColors:[^\r\n]*",
            b"%%DocumentProcessColors: Cyan Magenta Yellow Black",
            meta_bytes,
            count=1,
        )
        private["/AIMetaData"] = pdf.make_indirect(pikepdf.Stream(pdf, meta_bytes))


def clean_ai24_template_layers(pdf: pikepdf.Pdf) -> bool:
    """
    Khi làm sạch phôi bon (upload mẫu mới có sẵn tem/đường cắt cũ): chỉ xóa nội dung bên trong
    `Layer 1` và `Cut Layer` của luồng AI24, giữ nguyên 100% 6 layer & dấu bon gốc.
    """
    if len(pdf.pages) < 1:
        return False
    raw_ai = _extract_ai24_stream(pdf.pages[0])
    if raw_ai is None or zstandard is None:
        return False

    spans: list[tuple[int, int, bytes]] = []
    for target in ({"layer 1", "print layer"}, {"cut layer"}):
        sp = _find_layer_body_span(raw_ai, target)
        if sp is not None:
            spans.append((sp[0], sp[1], b""))

    if not spans:
        return False

    spans.sort(key=lambda item: item[0])
    out = bytearray()
    cursor = 0
    for start, end, replacement in spans:
        out.extend(raw_ai[cursor:start])
        out.extend(replacement)
        cursor = end
    out.extend(raw_ai[cursor:])

    cctx = zstandard.ZstdCompressor(level=3)
    compressed = cctx.compress(bytes(out))
    _write_ai24_chunks(pdf, pdf.pages[0], compressed)
    return True


def _find_layer_block_span(raw_ai: bytes, layer_names: set[str]) -> tuple[int, int] | None:
    """Tìm khoảng byte `(block_start, block_end)` trọn khối `%AI5_BeginLayer ... %AI5_EndLayer--` khớp tên layer."""
    pattern = re.compile(rb"%AI5_BeginLayer\r?\n.*?%AI5_EndLayer--", re.S)
    for match in pattern.finditer(raw_ai):
        block = match.group(0)
        ln_match = re.search(rb"\(([^)]+)\)\s+Ln\r?\n", block)
        if not ln_match:
            continue
        name = ln_match.group(1).decode("latin1", errors="replace").strip().lower()
        if name in layer_names:
            return match.start(), match.end()
    return None


_AI_PRINT_LAYER_COLORS: tuple[tuple[int, int, int, int], ...] = (
    (0, 79, 128, 255),   # Light Blue
    (6, 255, 128, 0),    # Orange
    (7, 79, 200, 128),   # Mint Green
    (8, 255, 79, 150),   # Pink
    (9, 160, 110, 255),  # Lavender
)


def has_ai24_private_stream(pdf: pikepdf.Pdf) -> bool:
    """Kiểm tra nhanh PDF phôi có chứa luồng native Illustrator `%AI24_ZStandard_Data` hay không."""
    if zstandard is None or len(pdf.pages) < 1:
        return False
    page_obj = pdf.pages[0].obj
    piece_info = page_obj.get("/PieceInfo")
    if not piece_info or "/Illustrator" not in piece_info:
        return False
    private = piece_info["/Illustrator"].get("/Private")
    if not private or int(private.get("/NumBlock", 0)) < 1 or "/AIPDFPrivateData1" not in private:
        return False
    first_chunk = bytes(private["/AIPDFPrivateData1"].read_bytes())
    return first_chunk.startswith(AI24_ZSTD_PREFIX)


def format_ai_print_layer_name(label: str, index_1based: int) -> str:
    """Chuyển tên mẫu tiếng Việt sang ASCII sạch an toàn cho chuỗi PostScript `( ... ) Ln` của Illustrator."""
    cleaned = label.replace("đ", "d").replace("Đ", "D")
    normalized = unicodedata.normalize("NFKD", cleaned)
    ascii_only = "".join(ch for ch in normalized if not unicodedata.combining(ch) and 32 <= ord(ch) <= 126)
    ascii_only = re.sub(r"[()\\]+", " ", ascii_only)
    ascii_only = re.sub(r"\s+", " ", ascii_only).strip()
    if ascii_only:
        prefix = f"Mau {index_1based} - "
        # Tránh lặp "Mau 1 - Mau 1"
        if ascii_only.lower() == f"mau {index_1based}":
            name = f"Layer {index_1based} - {ascii_only}"
        else:
            name = f"{prefix}{ascii_only}"
    else:
        name = f"Layer {index_1based}"
    return name[:64].strip()


def _write_sheet_rasters(
    writer: Any,
    sheet: ExportSheetItemSpec,
    raster_bundle: tuple[int, int, bytes, int, float, float] | None,
) -> None:
    if raster_bundle is None:
        return
    px_w, px_h, pixel_payload, begin_data_count, draw_w, draw_h = raster_bundle
    for pl in sheet.placements:
        a, b, c, d, tx, ty = _build_ai_raster_matrix(
            px_w=px_w,
            px_h=px_h,
            draw_width_mm=draw_w,
            draw_height_mm=draw_h,
            x_mm=pl.x_mm,
            y_mm=pl.y_mm,
            width_mm=pl.width_mm,
            height_mm=pl.height_mm,
            rotation_deg=pl.rotation_deg,
        )
        mat = f"[ {a:.6f} {b:.6f} {c:.6f} {d:.6f} {tx:.4f} {ty:.4f} ]"
        header = (
            "0 A\r\n"
            "0 Ap\r\n"
            "0 1 0 0 0 Xy\r\n"
            "%AI5_File:\r\n"
            "%AI5_BeginRaster\r\n"
            "() 1 XG\r\n"
            "/DeviceCMYK XN\r\n"
            f"{mat} {px_w} {px_h} 0 Xh\r\n"
            f"{mat} 0 0 {px_w} {px_h} {px_w} {px_h} 8 4 1 18 1 0 4 4 0 0\r\n"
            f"%%BeginData: {begin_data_count}\r\n"
            "XI\n"
        ).encode("latin1")
        footer = (
            "%%EndData\r\n"
            "XH\r\n"
            "%AI17_Begin_Content_if_version_gt:24 17\r\n"
            "300 300 Xr\r\n"
            "%AI17_End_Versioned_Content\r\n"
            "%AI5_EndRaster\r\n"
            "N\r\n"
        ).encode("latin1")
        writer.write(header)
        writer.write(pixel_payload)
        writer.write(footer)


def patch_ai24_private_layers(
    pdf: pikepdf.Pdf,
    sheets: list[ExportSheetItemSpec] | ExportSheetItemSpec,
    cut_layer_config: dict[str, Any],
) -> bool:
    """
    Vá trực tiếp luồng native Adobe Illustrator (`%AI24_ZStandard_Data`) trên trang 1 của PDF:
    - Khi xuất **1 mẫu**: giữ nguyên 6 layer phôi bon gốc (`Layer 1` chứa ảnh CMYK 300 DPI,
      `Cut Layer` chứa đường bế, giữ nguyên `Mark/Assist/Extra/Crease Layer`).
    - Khi xuất **nhiều mẫu cùng kích thước** (`len(sheets) >= 2`): tách mỗi mẫu thành 1 Print Layer
      riêng biệt (`Mau 1 - ...` bật mắt, `Mau 2 - ...` tắt mắt để thợ in bật/tắt nhanh từng mẫu),
      dùng chung `Cut Layer` và giữ nguyên toàn bộ `Mark/Assist/Extra/Crease Layer`.

    Dùng Zstandard streaming + Long Distance Matching (`enable_ldm=1`) nên file nén siêu gọn
    và RAM đỉnh trong Python chỉ tốn đúng 1 bản ảnh gốc mỗi mẫu.
    """
    sheet_list = [sheets] if isinstance(sheets, ExportSheetItemSpec) else list(sheets)
    if not sheet_list or len(pdf.pages) < 1 or zstandard is None:
        return False

    page = pdf.pages[0]
    raw_ai = _extract_ai24_stream(page)
    if raw_ai is None:
        return False

    # Cập nhật khai báo màu quy trình sang đủ 4 kênh CMYK
    raw_ai = re.sub(
        rb"%%DocumentProcessColors:[^\r\n]*",
        b"%%DocumentProcessColors: Cyan Magenta Yellow Black",
        raw_ai,
        count=1,
    )

    is_multi_sheet = len(sheet_list) > 1
    layer1_span = (
        _find_layer_block_span(raw_ai, {"layer 1", "print layer"})
        if is_multi_sheet
        else _find_layer_body_span(raw_ai, {"layer 1", "print layer"})
    )
    cut_span = _find_layer_body_span(raw_ai, {"cut layer"})
    if layer1_span is None and cut_span is None:
        return False

    # Chuẩn bị raster 1 lần duy nhất cho từng mẫu (chống trùng lặp RAM)
    raster_bundles: list[tuple[int, int, bytes, int, float, float] | None] = []
    if layer1_span is not None:
        for sh in sheet_list:
            if sh.image_path and sh.image_path.strip():
                img_abs = resolve_safe_path(sh.image_path, must_exist=True)
                draw_w = round(sh.artwork_width_mm + 2.0 * sh.bleed_pad_mm, 4)
                draw_h = round(sh.artwork_height_mm + 2.0 * sh.bleed_pad_mm, 4)
                px_w, px_h, pixel_payload, begin_data_count = _prepare_ai_cmyka_raster(img_abs, draw_w, draw_h)
                raster_bundles.append((px_w, px_h, pixel_payload, begin_data_count, draw_w, draw_h))
            else:
                raster_bundles.append(None)

    cut_bytes = _build_ai_cut_layer_bytes(sheet_list[0], cut_layer_config) if cut_span is not None else b""

    # Sắp xếp các vị trí chèn theo thứ tự byte tăng dần và nén stream trực tiếp bằng Zstandard LDM
    operations: list[tuple[int, int, str]] = []
    if layer1_span is not None:
        operations.append((layer1_span[0], layer1_span[1], "layer1"))
    if cut_span is not None:
        operations.append((cut_span[0], cut_span[1], "cut"))
    operations.sort(key=lambda op: op[0])

    # Chọn cửa sổ LDM vừa đủ theo kích thước 1 raster để tối ưu RAM trên VPS (16 MB cho tem thường, 32 MB cho tem khổ lớn)
    max_raster_bytes = max((len(b[2]) for b in raster_bundles if b is not None), default=0)
    win_log = 25 if max_raster_bytes > 6 * 1024 * 1024 else 24
    params = zstandard.ZstdCompressionParameters.from_level(
        1,
        enable_ldm=1,
        window_log=win_log,
    )
    cctx = zstandard.ZstdCompressor(compression_params=params)
    buf = io.BytesIO()

    with cctx.stream_writer(buf, closefd=False) as writer:
        cursor = 0
        for start, end, kind in operations:
            writer.write(raw_ai[cursor:start])
            if kind == "layer1":
                if not is_multi_sheet:
                    _write_sheet_rasters(writer, sheet_list[0], raster_bundles[0] if raster_bundles else None)
                    if raster_bundles:
                        raster_bundles[0] = None
                else:
                    for idx, sh in enumerate(sheet_list):
                        visible = 1 if idx == 0 else 0
                        color_idx, cr, cg, cb = _AI_PRINT_LAYER_COLORS[idx % len(_AI_PRINT_LAYER_COLORS)]
                        layer_name = format_ai_print_layer_name(sh.label, idx + 1)
                        xml_uid = "Layer_1" if idx == 0 else f"Layer_Print_{idx + 1}"
                        layer_open = (
                            "%AI5_BeginLayer\r\n"
                            f"1 1 1 {visible} 0 0 1 {color_idx} {cr} {cg} {cb} 0 50 0 Lb\r\n"
                            f"({layer_name}) Ln\r\n"
                            "0 AE\r\n"
                            "%_/ArtDictionary :\r\n"
                            f"%_/XMLUID : ({xml_uid}) ; (AI10_ArtUID) ,\r\n"
                            "%_;\r\n"
                            "%_\r\n"
                            "0 A\r\n"
                            "0 Xw\r\n"
                        ).encode("latin1")
                        writer.write(layer_open)
                        _write_sheet_rasters(writer, sh, raster_bundles[idx] if idx < len(raster_bundles) else None)
                        if idx < len(raster_bundles):
                            raster_bundles[idx] = None
                        layer_close = b"LB\r\n%AI5_EndLayer--"
                        if idx < len(sheet_list) - 1:
                            layer_close += b"\r\n"
                        writer.write(layer_close)
            elif kind == "cut":
                writer.write(cut_bytes)
            cursor = end
        writer.write(raw_ai[cursor:])

    _write_ai24_chunks(pdf, page, buf.getvalue())

    # Gỡ thumbnail & XMP cũ nhưng GIỮ nguyên `/LastModified` để khớp `/PieceInfo /Illustrator /LastModified`
    if "/Metadata" in pdf.Root:
        del pdf.Root["/Metadata"]
    for p_idx, pg in enumerate(pdf.pages):
        pg_obj = pg.obj
        for key in ("/Thumb", "/Metadata"):
            if key in pg_obj:
                del pg_obj[key]
        if p_idx > 0 and "/PieceInfo" in pg_obj:
            del pg_obj["/PieceInfo"]

    return True
