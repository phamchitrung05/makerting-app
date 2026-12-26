"""
Xuất file `.PLT` (HPGL máy bế Malibu Print) và `.SVG` đường cắt dự phòng (`plt_svg_builder.py`).

Bám sát 100% thông số cơ khí đã kiểm chứng từ `file cut.plt` ở Task I0:
- Tỉ lệ mặc định: `40 units/mm` (`16800 × 13200` cho khổ `330 × 420 mm`).
- Header chuẩn: `PS{H*40},{W*40},{mx*40},{my*40},4,{dia*40};MD0,0,{(H-2*my)*40},{(W-2*mx)*40},4;IN;PA;SP1;SP2;`
- Footer chuẩn: `PU;!PG;`
- Công thức đổi tọa độ đã xác minh sai số `±0.015 mm` trên 72/72 tem mẫu:
  `plt_x = round((sheet_y_top_mm - mark_offset_y_mm) * units_per_mm)`
  `plt_y = round((sheet_x_left_mm - mark_offset_x_mm) * units_per_mm)`
- Khử cong Cubic Bezier mượt thành polyline mịn (20 bước/cung ⇒ ~80 điểm/vòng tròn 4-cung giống `file cut.plt`)
  theo đúng thứ tự chạy dao Snake Path.
"""

from __future__ import annotations

import math
from pathlib import Path
from typing import Any

from app.features.imposition.schemas.export import ExportSheetItemSpec
from app.features.imposition.schemas.item import BezierSubpathOut
from app.features.imposition.schemas.layout import PlacementOut


def transform_local_point_mm(
    lx: float,
    ly: float,
    local_w: float,
    local_h: float,
    placement: PlacementOut,
) -> tuple[float, float]:
    """Đổi điểm cục bộ `(lx, ly)` trong `[0..local_w, 0..local_h]` sang tọa độ top-left trên tờ giấy."""
    cx = placement.x_mm + placement.width_mm * 0.5
    cy = placement.y_mm + placement.height_mm * 0.5
    ux = lx - local_w * 0.5
    uy = ly - local_h * 0.5

    rad = math.radians(placement.rotation_deg)
    c, s = math.cos(rad), math.sin(rad)
    rx = ux * c - uy * s
    ry = ux * s + uy * c
    return cx + rx, cy + ry


def _sample_cubic(
    p0: tuple[float, float],
    p1: tuple[float, float],
    p2: tuple[float, float],
    p3: tuple[float, float],
    steps: int,
) -> list[tuple[float, float]]:
    pts: list[tuple[float, float]] = []
    for k in range(1, steps + 1):
        t = k / float(steps)
        mt = 1.0 - t
        x = (mt**3) * p0[0] + 3.0 * (mt**2) * t * p1[0] + 3.0 * mt * (t**2) * p2[0] + (t**3) * p3[0]
        y = (mt**3) * p0[1] + 3.0 * (mt**2) * t * p1[1] + 3.0 * mt * (t**2) * p2[1] + (t**3) * p3[1]
        pts.append((x, y))
    return pts


def _fallback_rect_subpaths(w: float, h: float) -> list[BezierSubpathOut]:
    from app.features.imposition.schemas.item import BezierSegmentOut

    def line_seg(a: tuple[float, float], b: tuple[float, float]) -> BezierSegmentOut:
        return BezierSegmentOut(
            cp1=[a[0] + (b[0] - a[0]) / 3.0, a[1] + (b[1] - a[1]) / 3.0],
            cp2=[a[0] + (b[0] - a[0]) * (2.0 / 3.0), a[1] + (b[1] - a[1]) * (2.0 / 3.0)],
            end=[b[0], b[1]],
        )

    return [
        BezierSubpathOut(
            start=[0.0, 0.0],
            segments=[
                line_seg((0.0, 0.0), (w, 0.0)),
                line_seg((w, 0.0), (w, h)),
                line_seg((w, h), (0.0, h)),
                line_seg((0.0, h), (0.0, 0.0)),
            ],
            closed=True,
        )
    ]


def _resolve_plt_header(
    sheet_width_mm: float,
    sheet_height_mm: float,
    plt_profile: dict[str, Any],
) -> tuple[str, str, float, float, float, bool]:
    units_per_mm = float(plt_profile.get("units_per_mm") or 40.0)
    mx = float(plt_profile.get("mark_offset_x_mm") or 9.0)
    my = float(plt_profile.get("mark_offset_y_mm") or 9.0)
    dia = float(plt_profile.get("mark_diameter_mm") or 5.0)
    axis_swapped = bool(plt_profile.get("axis_swapped", True))

    header_raw = str(plt_profile.get("header_raw") or "").strip()
    if not header_raw:
        h_u = int(round(sheet_height_mm * units_per_mm))
        w_u = int(round(sheet_width_mm * units_per_mm))
        mx_u = int(round(mx * units_per_mm))
        my_u = int(round(my * units_per_mm))
        dia_u = int(round(dia * units_per_mm))
        span_h_u = int(round((sheet_height_mm - 2.0 * my) * units_per_mm))
        span_w_u = int(round((sheet_width_mm - 2.0 * mx) * units_per_mm))
        header_raw = f"PS{h_u},{w_u},{mx_u},{my_u},4,{dia_u};MD0,0,{span_h_u},{span_w_u},4;IN;PA;SP1;SP2;"
    elif not header_raw.endswith(";"):
        header_raw += ";"

    footer_raw = str(plt_profile.get("footer_raw") or "PU;!PG;").strip()
    if not footer_raw.endswith(";"):
        footer_raw += ";"

    return header_raw, footer_raw, units_per_mm, mx, my, axis_swapped


def build_plt_file(
    sheet: ExportSheetItemSpec,
    sheet_width_mm: float,
    sheet_height_mm: float,
    plt_profile: dict[str, Any],
    output_path: Path,
) -> tuple[int, int]:
    """
    Sinh file `.PLT` cho 1 mặt tờ bình theo thứ tự `cut_order` (Snake Path).
    Trả về `(size_bytes, cut_path_count)`.
    """
    header, footer, units_per_mm, mx, my, axis_swapped = _resolve_plt_header(
        sheet_width_mm,
        sheet_height_mm,
        plt_profile,
    )

    subpaths = sheet.bezier_paths if sheet.bezier_paths else _fallback_rect_subpaths(sheet.cut_width_mm, sheet.cut_height_mm)
    ordered_placements = sorted(sheet.placements, key=lambda p: (p.cut_order or p.index))

    chunks: list[str] = [header]
    cut_count = 0

    for pl in ordered_placements:
        for sp in subpaths:
            if not sp.segments:
                continue

            # Số bước chia mỗi cung Bezier: giữ mịn ~80 điểm cho hình tròn 4 cung
            steps_per_seg = 20 if len(sp.segments) <= 6 else 12
            p0 = transform_local_point_mm(sp.start[0], sp.start[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
            poly: list[tuple[float, float]] = [p0]
            curr = p0

            for seg in sp.segments:
                c1 = transform_local_point_mm(seg.cp1[0], seg.cp1[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
                c2 = transform_local_point_mm(seg.cp2[0], seg.cp2[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
                p3 = transform_local_point_mm(seg.end[0], seg.end[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)

                # Kiểm tra xem có phải đoạn thẳng không (tiết kiệm điểm thừa trên tem chữ nhật)
                chord = math.hypot(p3[0] - curr[0], p3[1] - curr[1])
                if chord < 1e-4:
                    continue
                d1 = abs((c1[0] - curr[0]) * (p3[1] - curr[1]) - (c1[1] - curr[1]) * (p3[0] - curr[0])) / chord
                d2 = abs((c2[0] - curr[0]) * (p3[1] - curr[1]) - (c2[1] - curr[1]) * (p3[0] - curr[0])) / chord

                if d1 < 0.01 and d2 < 0.01:
                    poly.append(p3)
                else:
                    poly.extend(_sample_cubic(curr, c1, c2, p3, steps_per_seg))
                curr = p3

            if sp.closed and poly and math.hypot(poly[-1][0] - poly[0][0], poly[-1][1] - poly[0][1]) > 0.01:
                poly.append(poly[0])

            def to_hpgl(pt: tuple[float, float]) -> tuple[int, int]:
                sx, sy = pt
                if axis_swapped:
                    return int(round((sy - my) * units_per_mm)), int(round((sx - mx) * units_per_mm))
                return int(round((sx - mx) * units_per_mm)), int(round((sy - my) * units_per_mm))

            x0, y0 = to_hpgl(poly[0])
            coords: list[str] = []
            for pt in poly[1:]:
                ux, uy = to_hpgl(pt)
                coords.append(f"{ux},{uy}")

            if coords:
                chunks.append(f"PU{x0},{y0};PD{','.join(coords)};")
                cut_count += 1

    chunks.append(footer)
    content = "".join(chunks).encode("latin1")
    output_path.parent.mkdir(parents=True, exist_ok=True)
    output_path.write_bytes(content)
    return len(content), cut_count


def build_svg_file(
    sheet: ExportSheetItemSpec,
    sheet_width_mm: float,
    sheet_height_mm: float,
    marks: list[dict[str, Any]],
    output_path: Path,
) -> int:
    """Sinh file `.SVG` đường cắt vector chuẩn milimét (tách lớp `mark-layer` và `cut-layer`)."""
    subpaths = sheet.bezier_paths if sheet.bezier_paths else _fallback_rect_subpaths(sheet.cut_width_mm, sheet.cut_height_mm)
    ordered_placements = sorted(sheet.placements, key=lambda p: (p.cut_order or p.index))

    mark_nodes: list[str] = []
    effective_marks = marks or [
        {"x_mm": 9.0, "y_mm": 9.0, "diameter_mm": 5.0},
        {"x_mm": sheet_width_mm - 9.0, "y_mm": 9.0, "diameter_mm": 5.0},
        {"x_mm": 9.0, "y_mm": sheet_height_mm - 9.0, "diameter_mm": 5.0},
        {"x_mm": sheet_width_mm - 9.0, "y_mm": sheet_height_mm - 9.0, "diameter_mm": 5.0},
    ]
    for mk in effective_marks:
        cx = float(mk.get("x_mm", 9.0))
        cy = float(mk.get("y_mm", 9.0))
        r = float(mk.get("diameter_mm", 5.0)) * 0.5
        mark_nodes.append(f'    <circle cx="{cx:.3f}" cy="{cy:.3f}" r="{r:.3f}" fill="#000000" />')

    cut_nodes: list[str] = []
    for pl in ordered_placements:
        for sp in subpaths:
            if not sp.segments:
                continue
            p0 = transform_local_point_mm(sp.start[0], sp.start[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
            parts = [f"M {p0[0]:.3f} {p0[1]:.3f}"]
            for seg in sp.segments:
                c1 = transform_local_point_mm(seg.cp1[0], seg.cp1[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
                c2 = transform_local_point_mm(seg.cp2[0], seg.cp2[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
                p3 = transform_local_point_mm(seg.end[0], seg.end[1], sheet.cut_width_mm, sheet.cut_height_mm, pl)
                parts.append(
                    f"C {c1[0]:.3f} {c1[1]:.3f} {c2[0]:.3f} {c2[1]:.3f} {p3[0]:.3f} {p3[1]:.3f}"
                )
            if sp.closed:
                parts.append("Z")
            cut_nodes.append(
                f'    <path d="{" ".join(parts)}" fill="none" stroke="#ff0099" stroke-width="0.1" />'
            )

    svg_text = (
        '<?xml version="1.0" encoding="UTF-8"?>\n'
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{sheet_width_mm:.3f}mm" height="{sheet_height_mm:.3f}mm" '
        f'viewBox="0 0 {sheet_width_mm:.3f} {sheet_height_mm:.3f}">\n'
        '  <g id="mark-layer">\n'
        + "\n".join(mark_nodes)
        + '\n  </g>\n'
        '  <g id="cut-layer">\n'
        + "\n".join(cut_nodes)
        + "\n  </g>\n</svg>\n"
    )

    raw = svg_text.encode("utf-8")
    output_path.parent.mkdir(parents=True, exist_ok=True)
    output_path.write_bytes(raw)
    return len(raw)
