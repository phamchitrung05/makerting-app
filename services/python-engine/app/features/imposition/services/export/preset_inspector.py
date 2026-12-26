"""
Phân tích phôi khổ giấy `.pdf` (chứa bon + Assist Layer) & `.plt` mẫu của máy bế (`preset_inspector.py`).

Trích xuất chính xác các thông số cơ khí đã hiệu chuẩn từ xưởng Malibu Print (Task I0):
- Từ `.pdf`: kích thước trang `mm`, danh sách OCG Layers (`Mark Layer`, `Assist Layer`, `Cut Layer`...),
  tọa độ & đường kính 4 dấu bon, khung vùng làm việc an toàn (`safe_box_mm`), cấu hình đường bế.
- Từ `.plt`: header `PS...;MD...;IN;PA;SP1;SP2;`, footer `PU;!PG;`, tỉ lệ `units_per_mm` (`40`),
  khoảng cách tâm bon, trục tọa độ và số đường cắt mẫu.
"""

from __future__ import annotations

import re
import zlib
from pathlib import Path
from typing import Any

import pikepdf
import pyclipper
import pymupdf

from app.core.config import get_settings
from app.features.imposition.schemas.layout import BoxMM
from app.features.imposition.schemas.preset import (
    MarginsOut,
    PresetInspectRequest,
    PresetInspectResponse,
    RegistrationMarkOut,
)
from app.core.security import resolve_safe_path
from app.features.imposition.services.export.ai_private_builder import clean_ai24_template_layers
from app.features.imposition.services.export.pdf_builder import strip_illustrator_private_data

PT_TO_MM = 25.4 / 72.0
_SKIP_PREVIEW_LAYERS = {"layer 1", "print layer", "cut layer"}


def _cmyk_to_hex(c: float, m: float, y: float, k: float) -> str:
    r = int(round(255 * (1.0 - min(1.0, max(0.0, c))) * (1.0 - min(1.0, max(0.0, k)))))
    g = int(round(255 * (1.0 - min(1.0, max(0.0, m))) * (1.0 - min(1.0, max(0.0, k)))))
    b = int(round(255 * (1.0 - min(1.0, max(0.0, y))) * (1.0 - min(1.0, max(0.0, k)))))
    return f"#{r:02x}{g:02x}{b:02x}"


def _rgb_to_hex(r: float, g: float, b: float) -> str:
    ri = int(round(255 * min(1.0, max(0.0, r))))
    gi = int(round(255 * min(1.0, max(0.0, g))))
    bi = int(round(255 * min(1.0, max(0.0, b))))
    return f"#{ri:02x}{gi:02x}{bi:02x}"


def _mat_mul(m1: tuple[float, ...], m2: tuple[float, ...]) -> tuple[float, ...]:
    """Nhân ma trận affine 2D chuẩn PDF (a, b, c, d, e, f) — áp m2 rồi tới m1."""
    a1, b1, c1, d1, e1, f1 = m1
    a2, b2, c2, d2, e2, f2 = m2
    return (
        a2 * a1 + b2 * c1,
        a2 * b1 + b2 * d1,
        c2 * a1 + d2 * c1,
        c2 * b1 + d2 * d1,
        e2 * a1 + f2 * c1 + e1,
        e2 * b1 + f2 * d1 + f1,
    )


def _apply_ctm(m: tuple[float, ...], x: float, y: float, height_mm: float) -> tuple[float, float]:
    """Biến đổi điểm `(x, y)` hệ PDF (pt, gốc dưới-trái) sang SVG `(x_mm, y_mm)` (gốc trên-trái)."""
    px = m[0] * x + m[2] * y + m[4]
    py = m[1] * x + m[3] * y + m[5]
    return round(px * PT_TO_MM, 3), round(height_mm - py * PT_TO_MM, 3)


def _extract_ocg_vectors_mm(pdf_path: Path, height_mm: float) -> list[dict[str, Any]]:
    """
    Trích xuất chính xác 100% vector (kể cả layer đang ẩn mặc định như `Assist Layer`)
    từ content stream `/OC /MCx BDC ... EMC` sang danh sách `<path>` SVG hệ milimét.
    Bỏ qua `Layer 1` / `Print Layer` / `Cut Layer` (nội dung in & bế động).
    """
    layers_out: list[dict[str, Any]] = []
    token_re = re.compile(r"/[A-Za-z0-9_]+|-?\d+(?:\.\d+)?|[A-Za-z*']+")

    with pikepdf.open(str(pdf_path)) as pdf:
        if len(pdf.pages) < 1:
            return layers_out

        page = pdf.pages[0]
        resources = page.get("/Resources", pikepdf.Dictionary())
        props = resources.get("/Properties", pikepdf.Dictionary())
        mc_to_layer: dict[str, tuple[str, bool]] = {}
        for mc_key, ocg_obj in props.items():
            try:
                lname = str(ocg_obj.get("/Name", "")).strip()
            except Exception:
                continue
            mc_to_layer[str(mc_key).lstrip("/")] = (lname, lname.lower() not in _SKIP_PREVIEW_LAYERS)

        contents = page.get("/Contents")
        if contents is None:
            return layers_out

        raw_bytes = (
            b"\n".join(bytes(s.read_bytes()) for s in contents)
            if isinstance(contents, pikepdf.Array)
            else bytes(contents.read_bytes())
        )
        raw_text = raw_bytes.decode("latin1", errors="replace")

        parts = re.split(r"(/OC\s+/(MC\d+)\s+BDC)", raw_text)
        if len(parts) <= 1:
            return layers_out

        idx = 1
        while idx + 2 < len(parts):
            mc_name = parts[idx + 1]
            body = parts[idx + 2].split("EMC", 1)[0]
            idx += 3

            meta = mc_to_layer.get(mc_name)
            if not meta or not meta[1]:
                continue

            layer_name = meta[0]
            paths: list[dict[str, Any]] = []
            stack: list[tuple[tuple[float, ...], float, str | None, str | None]] = []
            ctm: tuple[float, ...] = (1.0, 0.0, 0.0, 1.0, 0.0, 0.0)
            line_width_pt = 0.5
            fill_color: str | None = None
            stroke_color: str | None = None
            operands: list[str] = []
            cur_cmds: list[str] = []
            cur_pt: tuple[float, float] = (0.0, 0.0)

            for tok in token_re.findall(body):
                if tok.startswith("/") or re.fullmatch(r"-?\d+(?:\.\d+)?", tok):
                    operands.append(tok)
                    continue

                op = tok
                nums: list[float] = []
                try:
                    if op in {"q"}:
                        stack.append((ctm, line_width_pt, fill_color, stroke_color))
                    elif op == "Q":
                        if stack:
                            ctm, line_width_pt, fill_color, stroke_color = stack.pop()
                    elif op == "cm" and len(operands) >= 6:
                        nums = [float(v) for v in operands[-6:]]
                        ctm = _mat_mul(ctm, tuple(nums))
                    elif op == "w" and operands:
                        line_width_pt = float(operands[-1])
                    elif op == "k" and len(operands) >= 4:
                        nums = [float(v) for v in operands[-4:]]
                        fill_color = _cmyk_to_hex(*nums)
                    elif op == "K" and len(operands) >= 4:
                        nums = [float(v) for v in operands[-4:]]
                        stroke_color = _cmyk_to_hex(*nums)
                    elif op == "rg" and len(operands) >= 3:
                        nums = [float(v) for v in operands[-3:]]
                        fill_color = _rgb_to_hex(*nums)
                    elif op == "RG" and len(operands) >= 3:
                        nums = [float(v) for v in operands[-3:]]
                        stroke_color = _rgb_to_hex(*nums)
                    elif op == "g" and operands:
                        v = float(operands[-1])
                        fill_color = _rgb_to_hex(v, v, v)
                    elif op == "G" and operands:
                        v = float(operands[-1])
                        stroke_color = _rgb_to_hex(v, v, v)
                    elif op == "m" and len(operands) >= 2:
                        x, y = float(operands[-2]), float(operands[-1])
                        px, py = _apply_ctm(ctm, x, y, height_mm)
                        cur_cmds.append(f"M {px} {py}")
                        cur_pt = (x, y)
                    elif op == "l" and len(operands) >= 2:
                        x, y = float(operands[-2]), float(operands[-1])
                        px, py = _apply_ctm(ctm, x, y, height_mm)
                        cur_cmds.append(f"L {px} {py}")
                        cur_pt = (x, y)
                    elif op == "c" and len(operands) >= 6:
                        x1, y1, x2, y2, x3, y3 = [float(v) for v in operands[-6:]]
                        p1 = _apply_ctm(ctm, x1, y1, height_mm)
                        p2 = _apply_ctm(ctm, x2, y2, height_mm)
                        p3 = _apply_ctm(ctm, x3, y3, height_mm)
                        cur_cmds.append(f"C {p1[0]} {p1[1]} {p2[0]} {p2[1]} {p3[0]} {p3[1]}")
                        cur_pt = (x3, y3)
                    elif op == "re" and len(operands) >= 4:
                        x, y, rw, rh = [float(v) for v in operands[-4:]]
                        p1 = _apply_ctm(ctm, x, y, height_mm)
                        p2 = _apply_ctm(ctm, x + rw, y, height_mm)
                        p3 = _apply_ctm(ctm, x + rw, y + rh, height_mm)
                        p4 = _apply_ctm(ctm, x, y + rh, height_mm)
                        cur_cmds.append(
                            f"M {p1[0]} {p1[1]} L {p2[0]} {p2[1]} L {p3[0]} {p3[1]} L {p4[0]} {p4[1]} Z"
                        )
                        cur_pt = (x, y)
                    elif op == "h":
                        cur_cmds.append("Z")
                    elif op == "n":
                        # Clipping path (không vẽ ra màn hình)
                        cur_cmds = []
                    elif op in {"S", "s", "f", "F", "f*", "B", "B*", "b", "b*"}:
                        if cur_cmds:
                            if op in {"s", "b", "b*"}:
                                cur_cmds.append("Z")
                            do_stroke = op in {"S", "s", "B", "B*", "b", "b*"}
                            do_fill = op in {"f", "F", "f*", "B", "B*", "b", "b*"}
                            # Bỏ qua fill trắng/rỗng thuần (CMYK 0,0,0,0 hoặc #ffffff) gây che nền giấy
                            eff_fill = fill_color if (do_fill and fill_color and fill_color.lower() != "#ffffff") else None
                            eff_stroke = stroke_color if do_stroke else None
                            if eff_fill or eff_stroke:
                                paths.append(
                                    {
                                        "d": " ".join(cur_cmds),
                                        "fill": eff_fill,
                                        "stroke": eff_stroke,
                                        "stroke_width_mm": round(line_width_pt * PT_TO_MM, 3),
                                        "fill_rule": "evenodd" if "*" in op else "nonzero",
                                    }
                                )
                        cur_cmds = []
                except ValueError:
                    pass
                operands = []

            if paths:
                layers_out.append({"name": layer_name, "paths": paths})

    return layers_out


def _classify_corner(x_mm: float, y_mm: float, w_mm: float, h_mm: float) -> str:
    horiz = "left" if x_mm < w_mm * 0.5 else "right"
    vert = "top" if y_mm < h_mm * 0.5 else "bottom"
    return f"{vert}_{horiz}"


def _extract_marks_from_pdf_stream(raw_stream: str, width_mm: float, height_mm: float) -> list[RegistrationMarkOut]:
    """
    Tìm các dấu bon tròn đen trong `Mark Layer` (hoặc toàn stream nếu không có OCG).
    Hỗ trợ định dạng Illustrator 4-bezier circle (`q 1 0 0 1 x y cm ... 14.173 ... f*`).
    """
    blocks = re.split(r"(/OC\s+/MC\d+\s+BDC)", raw_stream)
    search_text = raw_stream
    # Ưu tiên đọc đúng block chứa bon tròn nhỏ (đường kính ~3..12 mm)
    marks: list[RegistrationMarkOut] = []

    for m in re.finditer(
        r"q\s+1\s+0\s+0\s+1\s+([\d.-]+)\s+([\d.-]+)\s+cm\s*(.*?)Q",
        search_text,
        re.S,
    ):
        tx_pt, ty_pt = float(m.group(1)), float(m.group(2))
        body = m.group(3)
        if " c" not in body or ("f*" not in body and "\nf" not in body):
            continue

        # Tìm các cặp tọa độ trong đường cong bezier cục bộ
        nums = [float(v) for v in re.findall(r"-?\d+(?:\.\d+)?", body)]
        if len(nums) < 12:
            continue

        xs = [nums[i] for i in range(0, len(nums) - 1, 2)]
        ys = [nums[i + 1] for i in range(0, len(nums) - 1, 2)]
        dx_mm = (max(xs) - min(xs)) * PT_TO_MM
        dy_mm = (max(ys) - min(ys)) * PT_TO_MM

        # Bon tròn máy bế thường có đường kính 3..12 mm và tròn đều
        if not (3.0 <= dx_mm <= 12.0 and 3.0 <= dy_mm <= 12.0 and abs(dx_mm - dy_mm) <= 0.5):
            continue

        cx_mm = (tx_pt + (min(xs) + max(xs)) * 0.5) * PT_TO_MM
        cy_bottom_mm = (ty_pt + (min(ys) + max(ys)) * 0.5) * PT_TO_MM
        cy_top_mm = height_mm - cy_bottom_mm

        # Chỉ giữ dấu bon nằm ở vùng mép góc (trong 30mm tính từ cạnh)
        near_x = cx_mm <= 30.0 or (width_mm - cx_mm) <= 30.0
        near_y = cy_top_mm <= 30.0 or (height_mm - cy_top_mm) <= 30.0
        if not (near_x and near_y):
            continue

        marks.append(
            RegistrationMarkOut(
                corner=_classify_corner(cx_mm, cy_top_mm, width_mm, height_mm),
                x_mm=round(cx_mm, 3),
                y_mm=round(cy_top_mm, 3),
                diameter_mm=round((dx_mm + dy_mm) * 0.5, 3),
            )
        )

    # Khử trùng theo góc
    unique: dict[str, RegistrationMarkOut] = {}
    for mk in marks:
        unique.setdefault(mk.corner, mk)

    order = ["top_left", "top_right", "bottom_left", "bottom_right"]
    return [unique[c] for c in order if c in unique]


def _parse_path_segments_mm(d_str: str) -> list[tuple[tuple[float, float], tuple[float, float]]]:
    """Tách chuỗi SVG path (`M`, `L`, `Z`) sang danh sách đoạn thẳng 2D (mm)."""
    tokens = re.findall(r"[MLZmlz]|-?\d+(?:\.\d+)?", d_str)
    segments: list[tuple[tuple[float, float], tuple[float, float]]] = []
    idx = 0
    cmd = ""
    cur: tuple[float, float] | None = None
    start: tuple[float, float] | None = None

    while idx < len(tokens):
        tok = tokens[idx]
        if tok in {"M", "L", "Z", "m", "l", "z"}:
            cmd = tok
            idx += 1
            if cmd in {"Z", "z"}:
                if cur is not None and start is not None:
                    if abs(cur[0] - start[0]) > 1e-4 or abs(cur[1] - start[1]) > 1e-4:
                        segments.append((cur, start))
                    cur = start
                continue
        if cmd in {"M", "L"} and idx + 1 < len(tokens):
            x = float(tokens[idx])
            y = float(tokens[idx + 1])
            idx += 2
            pt = (x, y)
            if cmd == "M":
                cur = pt
                start = pt
                cmd = "L"
            else:
                if cur is not None and (abs(cur[0] - pt[0]) > 1e-4 or abs(cur[1] - pt[1]) > 1e-4):
                    segments.append((cur, pt))
                cur = pt
        else:
            idx += 1

    return segments


def _chain_segments_to_polygons(
    segments: list[tuple[tuple[float, float], tuple[float, float]]],
    eps: float = 0.15,
) -> list[list[tuple[float, float]]]:
    """Nối các đoạn thẳng rời (Illustrator hay tách từng cạnh bằng `M...L...`) thành đa giác kín."""
    if len(segments) < 3:
        return []

    def _same(a: tuple[float, float], b: tuple[float, float]) -> bool:
        return abs(a[0] - b[0]) <= eps and abs(a[1] - b[1]) <= eps

    used = [False] * len(segments)
    polygons: list[list[tuple[float, float]]] = []

    for start_idx in range(len(segments)):
        if used[start_idx]:
            continue
        used[start_idx] = True
        p0, p1 = segments[start_idx]
        chain = [p0, p1]

        while True:
            tail = chain[-1]
            if len(chain) >= 4 and _same(tail, chain[0]):
                polygons.append(chain[:-1])
                break

            found_idx = -1
            next_pt: tuple[float, float] | None = None
            for j, (a, b) in enumerate(segments):
                if used[j]:
                    continue
                if _same(a, tail):
                    found_idx = j
                    next_pt = b
                    break
                if _same(b, tail):
                    found_idx = j
                    next_pt = a
                    break

            if found_idx < 0 or next_pt is None:
                break

            used[found_idx] = True
            chain.append(next_pt)

    return polygons


def _polygon_area_abs(pts: list[tuple[float, float]]) -> float:
    n = len(pts)
    if n < 3:
        return 0.0
    area2 = 0.0
    for i in range(n):
        x1, y1 = pts[i]
        x2, y2 = pts[(i + 1) % n]
        area2 += x1 * y2 - x2 * y1
    return abs(area2) * 0.5


def _extract_assist_zone(
    preview_layers: list[dict[str, Any]],
    width_mm: float,
    height_mm: float,
) -> tuple[MarginsOut, BoxMM, list[BoxMM]] | None:
    """
    Đọc đa giác vùng bế thực từ `Assist Layer` của file PDF phôi:
    - Trả về khung bao ngoài `outer_box` (vd `325 × 415 mm`, gốc `2.5, 2.5`) và
      danh sách các ô khuyết góc `keepout_rects` (= `outer_box - assist_polygon`) quanh 4 dấu bon.
    """
    assist_segments: list[tuple[tuple[float, float], tuple[float, float]]] = []
    for layer in preview_layers:
        if str(layer.get("name", "")).strip().lower() != "assist layer":
            continue
        for p in layer.get("paths") or []:
            d_str = str(p.get("d", ""))
            if d_str:
                assist_segments.extend(_parse_path_segments_mm(d_str))

    if len(assist_segments) < 4:
        return None

    polygons = _chain_segments_to_polygons(assist_segments)
    best_poly: list[tuple[float, float]] | None = None
    best_area = 0.0
    for poly in polygons:
        xs = [pt[0] for pt in poly]
        ys = [pt[1] for pt in poly]
        bw = max(xs) - min(xs)
        bh = max(ys) - min(ys)
        if bw < width_mm * 0.5 or bh < height_mm * 0.5:
            continue
        area = _polygon_area_abs(poly)
        if area > best_area:
            best_area = area
            best_poly = poly

    if best_poly is None:
        return None

    min_x = round(max(0.0, min(pt[0] for pt in best_poly)), 3)
    min_y = round(max(0.0, min(pt[1] for pt in best_poly)), 3)
    max_x = round(min(width_mm, max(pt[0] for pt in best_poly)), 3)
    max_y = round(min(height_mm, max(pt[1] for pt in best_poly)), 3)
    if max_x - min_x < 10.0 or max_y - min_y < 10.0:
        return None

    scale = 1000.0
    outer_rect_scaled = [
        (int(round(min_x * scale)), int(round(min_y * scale))),
        (int(round(max_x * scale)), int(round(min_y * scale))),
        (int(round(max_x * scale)), int(round(max_y * scale))),
        (int(round(min_x * scale)), int(round(max_y * scale))),
    ]
    assist_poly_scaled = [(int(round(x * scale)), int(round(y * scale))) for x, y in best_poly]

    pc = pyclipper.Pyclipper()
    pc.AddPath(outer_rect_scaled, pyclipper.PT_SUBJECT, True)
    pc.AddPath(assist_poly_scaled, pyclipper.PT_CLIP, True)
    diff_polys = pc.Execute(pyclipper.CT_DIFFERENCE, pyclipper.PFT_EVENODD, pyclipper.PFT_EVENODD)

    keepout_rects: list[BoxMM] = []
    for kp in diff_polys:
        if len(kp) < 3:
            continue
        kxs = [pt[0] / scale for pt in kp]
        kys = [pt[1] / scale for pt in kp]
        kx0 = round(max(min_x, min(kxs)), 3)
        ky0 = round(max(min_y, min(kys)), 3)
        kx1 = round(min(max_x, max(kxs)), 3)
        ky1 = round(min(max_y, max(kys)), 3)
        kw = round(kx1 - kx0, 3)
        kh = round(ky1 - ky0, 3)
        if kw >= 0.5 and kh >= 0.5:
            keepout_rects.append(BoxMM(x=kx0, y=ky0, width=kw, height=kh))

    keepout_rects.sort(key=lambda r: (round(r.y, 2), round(r.x, 2)))

    margins = MarginsOut(
        top_mm=round(min_y, 2),
        right_mm=round(max(0.0, width_mm - max_x), 2),
        bottom_mm=round(max(0.0, height_mm - max_y), 2),
        left_mm=round(min_x, 2),
    )
    outer_box = BoxMM(
        x=min_x,
        y=min_y,
        width=round(max_x - min_x, 3),
        height=round(max_y - min_y, 3),
    )
    return margins, outer_box, keepout_rects


def _compute_safe_box(
    width_mm: float,
    height_mm: float,
    marks: list[RegistrationMarkOut],
    preview_layers: list[dict[str, Any]] | None = None,
) -> tuple[MarginsOut, BoxMM, list[BoxMM]]:
    """
    Tính vùng làm việc an toàn theo thứ tự ưu tiên:
    1. Nếu PDF có `Assist Layer` chứa đa giác vùng bế thực → dùng khung bao ngoài + các ô khuyết góc `keepout_rects`.
    2. Dự phòng khi không có `Assist Layer` nhưng có 4 dấu bon → trừ thẳng 2 biên trái/phải qua tâm bon.
    3. Dự phòng tối thiểu khi thiếu bon → lề 12mm đều 4 cạnh.
    """
    if preview_layers:
        assist_zone = _extract_assist_zone(preview_layers, width_mm, height_mm)
        if assist_zone is not None:
            return assist_zone

    if len(marks) >= 4:
        left_marks = [m for m in marks if m.x_mm < width_mm * 0.5]
        right_marks = [m for m in marks if m.x_mm >= width_mm * 0.5]
        margin_left = round(max(m.x_mm + m.diameter_mm * 0.5 + 0.5 for m in left_marks), 2)
        margin_right = round(max((width_mm - m.x_mm) + m.diameter_mm * 0.5 + 0.5 for m in right_marks), 2)
        margin_top = 2.5
        margin_bottom = 2.5
    else:
        margin_left = 12.0
        margin_right = 12.0
        margin_top = 12.0
        margin_bottom = 12.0

    margins = MarginsOut(
        top_mm=margin_top,
        right_mm=margin_right,
        bottom_mm=margin_bottom,
        left_mm=margin_left,
    )
    safe_box = BoxMM(
        x=margin_left,
        y=margin_top,
        width=round(max(10.0, width_mm - margin_left - margin_right), 3),
        height=round(max(10.0, height_mm - margin_top - margin_bottom), 3),
    )
    return margins, safe_box, []


def inspect_pdf_template(pdf_path: Path) -> dict[str, Any]:
    """Đọc toàn bộ thông số hình học, OCG Layer và dấu bon từ file `.pdf`."""
    doc = pymupdf.open(str(pdf_path))
    try:
        if doc.page_count < 1:
            raise ValueError("File PDF phôi không có trang nào.")

        page = doc[0]
        width_mm = round(float(page.rect.width) * PT_TO_MM, 3)
        height_mm = round(float(page.rect.height) * PT_TO_MM, 3)

        ocgs = doc.get_ocgs() or {}
        pdf_layers = [
            {
                "xref": int(xref),
                "name": str(info.get("name", "")),
                "default_on": bool(info.get("on", True)),
            }
            for xref, info in ocgs.items()
        ]

        # Giải nén content stream để trích dấu bon & kiểm tra nét Cut Layer
        raw_bytes = page.read_contents()
        raw_stream = raw_bytes.decode("latin1", errors="replace")

        marks = _extract_marks_from_pdf_stream(raw_stream, width_mm, height_mm)
        preview_layers = _extract_ocg_vectors_mm(pdf_path, height_mm)
        margins, safe_box, keepout_rects = _compute_safe_box(width_mm, height_mm, marks, preview_layers)

        # Kiểm tra độ dày nét Cut Layer (nếu có trong file mẫu)
        stroke_match = re.search(r"([\d.]+)\s+w\b", raw_stream)
        stroke_pt = float(stroke_match.group(1)) if stroke_match else 0.283

        has_cut_layer = any(layer["name"].lower() == "cut layer" for layer in pdf_layers)
        has_mark_layer = any(layer["name"].lower() == "mark layer" for layer in pdf_layers)
        has_assist_layer = any(layer["name"].lower() == "assist layer" for layer in pdf_layers)

        cut_layer_config = {
            "layer_name": "Cut Layer",
            "has_ocg_cut_layer": has_cut_layer,
            "has_ocg_mark_layer": has_mark_layer,
            "has_ocg_assist_layer": has_assist_layer,
            "stroke_width_pt": round(stroke_pt, 3),
            "stroke_cmyk": [0, 0, 0, 1],
            "requires_spot_color": False,
            "spot_color_name": None,
            "print_color_space": "DeviceRGB",
            "preview_layers": preview_layers,
        }

        return {
            "width_mm": width_mm,
            "height_mm": height_mm,
            "margins_mm": margins,
            "safe_box_mm": safe_box,
            "keepout_rects_mm": keepout_rects,
            "marks": marks,
            "pdf_layers": pdf_layers,
            "cut_layer_config": cut_layer_config,
        }
    finally:
        doc.close()


def extract_clean_bon_pdf(source_pdf: Path, target_pdf: Path) -> Path:
    """
    Nếu file `.pdf` tải lên đang chứa hình tem cũ trên `Layer 1` / đường cắt trên `Cut Layer`,
    hàm tự tách bỏ nội dung `Layer 1` & `Cut Layer` và giữ nguyên `Mark Layer`, `Assist Layer`,
    `Extra Layer`, `Crease Layer` để tạo phôi bon trắng siêu nhẹ.
    """
    with pikepdf.open(str(source_pdf)) as pdf:
        if len(pdf.pages) < 1:
            raise ValueError("File PDF nguồn không có trang nào.")

        page = pdf.pages[0]
        resources = page.get("/Resources", pikepdf.Dictionary())
        props = resources.get("/Properties", pikepdf.Dictionary())

        # Xác định các tag /MC* thuộc Layer 1 hoặc Cut Layer
        strip_tags: set[str] = set()
        for mc_key, ocg_obj in props.items():
            try:
                name = str(ocg_obj.get("/Name", "")).strip().lower()
            except Exception:
                name = ""
            if name in {"layer 1", "print layer", "cut layer"}:
                strip_tags.add(str(mc_key).lstrip("/"))

        contents = page.get("/Contents")
        if contents is not None and strip_tags:
            if isinstance(contents, pikepdf.Array):
                raw_bytes = b"\n".join(bytes(stream.read_bytes()) for stream in contents)
            else:
                raw_bytes = bytes(contents.read_bytes())

            raw_text = raw_bytes.decode("latin1", errors="replace")
            parts = re.split(r"(/OC\s+/(MC\d+)\s+BDC)", raw_text)
            if len(parts) > 1:
                rebuilt: list[str] = [parts[0]]
                idx = 1
                while idx + 2 < len(parts):
                    full_tag = parts[idx]
                    mc_name = parts[idx + 1]
                    body = parts[idx + 2]
                    if mc_name in strip_tags:
                        rebuilt.append(f"{full_tag}\nEMC\n")
                    else:
                        rebuilt.append(full_tag + body)
                    idx += 3
                new_stream = "".join(rebuilt).encode("latin1")
                page["/Contents"] = pdf.make_stream(new_stream)

                # Xóa ảnh tem cũ không còn dùng trong XObject
                if "/XObject" in resources:
                    del resources["/XObject"]

        # Bảo toàn nguyên vẹn 6 layer gốc trong luồng AI24 (chỉ dọn nội dung cũ của Layer 1 & Cut Layer)
        if not clean_ai24_template_layers(pdf):
            strip_illustrator_private_data(pdf)

        target_pdf.parent.mkdir(parents=True, exist_ok=True)
        pdf.save(str(target_pdf), compress_streams=True, object_stream_mode=pikepdf.ObjectStreamMode.disable)

    return target_pdf


def inspect_plt_template(plt_path: Path) -> dict[str, Any]:
    """Phân tích header/footer, tỉ lệ `units/mm`, khoảng cách bon và trục tọa độ từ `.plt` mẫu."""
    text = plt_path.read_text(encoding="latin1", errors="replace").strip()
    commands = [cmd.strip() for cmd in text.split(";") if cmd.strip()]

    units_per_mm = 40.0
    ps_params: list[float] = []
    md_params: list[float] = []
    header_cmds: list[str] = []
    cut_path_count = 0

    for cmd in commands:
        if cmd.startswith(("PU", "PD", "!PG")):
            if cmd.startswith("PD"):
                cut_path_count += 1
            continue

        if not cut_path_count:
            header_cmds.append(cmd)

        if cmd.startswith("PS"):
            ps_params = [float(v) for v in re.findall(r"-?\d+(?:\.\d+)?", cmd[2:])]
        elif cmd.startswith("MD"):
            md_params = [float(v) for v in re.findall(r"-?\d+(?:\.\d+)?", cmd[2:])]

    footer_cmds: list[str] = []
    for cmd in reversed(commands):
        if cmd.startswith(("!PG", "PU")) and "," not in cmd:
            footer_cmds.insert(0, cmd)
        else:
            break

    sheet_height_mm = round(ps_params[0] / units_per_mm, 3) if len(ps_params) >= 1 else None
    sheet_width_mm = round(ps_params[1] / units_per_mm, 3) if len(ps_params) >= 2 else None
    mark_offset_x_mm = round(ps_params[2] / units_per_mm, 3) if len(ps_params) >= 3 else 9.0
    mark_offset_y_mm = round(ps_params[3] / units_per_mm, 3) if len(ps_params) >= 4 else 9.0
    mark_count = int(ps_params[4]) if len(ps_params) >= 5 else 4
    mark_diameter_mm = round(ps_params[5] / units_per_mm, 3) if len(ps_params) >= 6 else 5.0

    mark_span_height_mm = round(md_params[2] / units_per_mm, 3) if len(md_params) >= 3 else None
    mark_span_width_mm = round(md_params[3] / units_per_mm, 3) if len(md_params) >= 4 else None

    return {
        "units_per_mm": units_per_mm,
        "header_raw": ";".join(header_cmds) + (";" if header_cmds else ""),
        "footer_raw": ";".join(footer_cmds) + (";" if footer_cmds else "PU;!PG;"),
        "sheet_height_mm": sheet_height_mm,
        "sheet_width_mm": sheet_width_mm,
        "mark_offset_x_mm": mark_offset_x_mm,
        "mark_offset_y_mm": mark_offset_y_mm,
        "mark_count": mark_count,
        "mark_diameter_mm": mark_diameter_mm,
        "mark_span_height_mm": mark_span_height_mm,
        "mark_span_width_mm": mark_span_width_mm,
        "origin_at_mark": "top_left",
        "axis_swapped": True,
        "sample_cut_paths": cut_path_count,
    }


def inspect_preset_files(request: PresetInspectRequest) -> PresetInspectResponse:
    """Điều phối đọc cả `.pdf` bon và `.plt` mẫu trong path-jail rồi hợp nhất kết quả."""
    settings = get_settings()
    warnings: list[str] = []
    pdf_info: dict[str, Any] | None = None
    plt_info: dict[str, Any] = {}
    clean_pdf_rel: str | None = None

    if request.template_pdf_path and request.template_pdf_path.strip():
        pdf_path = resolve_safe_path(request.template_pdf_path, must_exist=True)
        pdf_info = inspect_pdf_template(pdf_path)

        if request.extract_clean_pdf_path and request.extract_clean_pdf_path.strip():
            clean_target = resolve_safe_path(request.extract_clean_pdf_path, must_exist=False)
            extract_clean_bon_pdf(pdf_path, clean_target)
            clean_pdf_rel = clean_target.relative_to(settings.allowed_base_dir).as_posix()

    if request.template_plt_path and request.template_plt_path.strip():
        plt_path = resolve_safe_path(request.template_plt_path, must_exist=True)
        plt_info = inspect_plt_template(plt_path)

    if pdf_info is not None:
        width_mm = pdf_info["width_mm"]
        height_mm = pdf_info["height_mm"]
        margins_mm = pdf_info["margins_mm"]
        safe_box_mm = pdf_info["safe_box_mm"]
        keepout_rects_mm = pdf_info["keepout_rects_mm"]
        marks = pdf_info["marks"]
        pdf_layers = pdf_info["pdf_layers"]
        cut_layer_config = pdf_info["cut_layer_config"]

        if len(marks) < 4:
            warnings.append(
                f"Chỉ phát hiện {len(marks)}/4 dấu bon trong PDF; đang áp lề dự phòng 12mm mỗi cạnh."
            )

        if plt_info.get("sheet_width_mm") and abs(plt_info["sheet_width_mm"] - width_mm) > 1.0:
            warnings.append(
                f"Khổ rộng PDF ({width_mm}mm) lệch với PLT ({plt_info['sheet_width_mm']}mm)."
            )
        if plt_info.get("sheet_height_mm") and abs(plt_info["sheet_height_mm"] - height_mm) > 1.0:
            warnings.append(
                f"Khổ cao PDF ({height_mm}mm) lệch với PLT ({plt_info['sheet_height_mm']}mm)."
            )
    else:
        width_mm = float(plt_info.get("sheet_width_mm") or 330.0)
        height_mm = float(plt_info.get("sheet_height_mm") or 420.0)
        mx = float(plt_info.get("mark_offset_x_mm") or 9.0)
        dia = float(plt_info.get("mark_diameter_mm") or 5.0)
        marks = [
            RegistrationMarkOut(corner="top_left", x_mm=mx, y_mm=mx, diameter_mm=dia),
            RegistrationMarkOut(corner="top_right", x_mm=round(width_mm - mx, 3), y_mm=mx, diameter_mm=dia),
            RegistrationMarkOut(corner="bottom_left", x_mm=mx, y_mm=round(height_mm - mx, 3), diameter_mm=dia),
            RegistrationMarkOut(
                corner="bottom_right",
                x_mm=round(width_mm - mx, 3),
                y_mm=round(height_mm - mx, 3),
                diameter_mm=dia,
            ),
        ]
        margins_mm, safe_box_mm, keepout_rects_mm = _compute_safe_box(width_mm, height_mm, marks)
        pdf_layers = []
        cut_layer_config = {
            "layer_name": "Cut Layer",
            "stroke_width_pt": 0.283,
            "stroke_cmyk": [0, 0, 0, 1],
            "requires_spot_color": False,
        }

    return PresetInspectResponse(
        ok=True,
        width_mm=width_mm,
        height_mm=height_mm,
        margins_mm=margins_mm,
        safe_box_mm=safe_box_mm,
        keepout_rects_mm=keepout_rects_mm,
        marks=marks,
        pdf_layers=pdf_layers,
        cut_layer_config=cut_layer_config,
        plt_profile=plt_info,
        clean_pdf_path=clean_pdf_rel,
        warnings=warnings,
    )
