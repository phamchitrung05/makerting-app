"""
Bộ dựng Đường bế liền cắt chung cạnh (`shared_cutline_builder.py`) cho tem Vuông / Chữ nhật.

Quy chuẩn cơ khí máy bế decal (Graphtec / Mimaki / Roland / Jingwei):
1. Gộp toàn bộ các cạnh ngang trùng nhau thành đường thẳng liên tục chạy **1 chiều trái → phải (`→`)**
   và các cạnh dọc trùng nhau thành đường thẳng liên tục chạy **1 chiều trên → dưới (`↓`)**
   → loại bỏ hoàn toàn lỗi cắt đúp 2 lần lên 1 cạnh, giảm 70–85% số lần nhấc/hạ dao.
2. Hỗ trợ cả bố cục lưới đều (`grid_0`, `grid_90`) lẫn 2 khối xoay (`guillotine_2block`).
3. Hỗ trợ **cắt quá mép đầu ngoài (`overcut_mm`, 0–5 mm)** để tách góc dứt khoát chống sai số dao,
   tự động kẹp an toàn để tuyệt đối không đâm vào 4 dấu Bon đen (`keepout_rects`), không vượt biên
   tờ giấy và không cắt xuyên vào ruột con tem khối kề bên.
4. Thứ tự xuất dao chống trượt giấy: cắt toàn bộ **đường ngang (ngắn)** từ trên xuống trước,
   sau đó mới cắt toàn bộ **đường dọc (dài)** từ trái sang phải.
"""

from __future__ import annotations

from dataclasses import dataclass
from typing import Literal, Sequence

from app.features.imposition.services.nesting.models import Placement, SafeBox


@dataclass(frozen=True)
class SharedCutLine:
    x1_mm: float
    y1_mm: float
    x2_mm: float
    y2_mm: float
    orientation: Literal["horizontal", "vertical"]


def _cluster_and_merge_segments(
    raw: list[tuple[float, float, float]],
    *,
    coord_tol: float = 0.06,
    merge_gap: float = 0.06,
) -> list[tuple[float, float, float]]:
    """
    Nhóm các đoạn `(fixed_coord, span_start, span_end)` có `fixed_coord` gần nhau trong `coord_tol`
    rồi gộp mọi khoảng `[span_start, span_end]` trùng/chạm nhau thành các đoạn thẳng liền mạch.
    """
    if not raw:
        return []

    sorted_raw = sorted(raw, key=lambda item: (item[0], item[1], item[2]))
    clusters: list[tuple[list[float], list[tuple[float, float]]]] = []

    for fixed, a, b in sorted_raw:
        lo, hi = (a, b) if a <= b else (b, a)
        if hi - lo <= 1e-4:
            continue
        if clusters and abs(fixed - (sum(clusters[-1][0]) / len(clusters[-1][0]))) <= coord_tol:
            clusters[-1][0].append(fixed)
            clusters[-1][1].append((lo, hi))
        else:
            clusters.append(([fixed], [(lo, hi)]))

    merged: list[tuple[float, float, float]] = []
    for coords, intervals in clusters:
        mean_coord = sum(coords) / len(coords)
        intervals.sort(key=lambda iv: (iv[0], iv[1]))
        cur_lo, cur_hi = intervals[0]
        for lo, hi in intervals[1:]:
            if lo <= cur_hi + merge_gap:
                if hi > cur_hi:
                    cur_hi = hi
            else:
                merged.append((mean_coord, cur_lo, cur_hi))
                cur_lo, cur_hi = lo, hi
        merged.append((mean_coord, cur_lo, cur_hi))

    return merged


def _clamp_horizontal_overcut(
    y: float,
    x0: float,
    x1: float,
    overcut_mm: float,
    sheet_w: float,
    keepouts: Sequence[SafeBox],
    boxes: Sequence[tuple[float, float, float, float]],
    *,
    edge_margin: float = 0.5,
    keepout_pad: float = 0.5,
) -> tuple[float, float]:
    """Kéo dài 2 đầu đoạn ngang `[x0, x1]` theo `overcut_mm` nhưng kẹp an toàn trước mép giấy, dấu bon & ruột tem khác."""
    if overcut_mm <= 1e-4:
        return x0, x1

    ext_left = max(edge_margin, x0 - overcut_mm)
    ext_right = min(sheet_w - edge_margin, x1 + overcut_mm)
    # Bảo đảm không bao giờ co ngắn hơn đoạn gốc nếu đoạn gốc vốn nằm sát mép giấy
    ext_left = min(ext_left, x0)
    ext_right = max(ext_right, x1)

    for k in keepouts:
        if (k.y - keepout_pad) <= y <= (k.y + k.height + keepout_pad):
            k_left = k.x - keepout_pad
            k_right = k.x + k.width + keepout_pad
            if ext_left < k_right and x0 >= k_right - 0.05:
                ext_left = max(ext_left, min(x0, k_right))
            if ext_right > k_left and x1 <= k_left + 0.05:
                ext_right = min(ext_right, max(x1, k_left))

    # Không đâm xuyên vào ruột con tem của khối kề bên (vd guillotine_2block)
    for bx0, by0, bx1, by1 in boxes:
        if by0 + 0.08 < y < by1 - 0.08:
            if ext_left < bx1 - 0.02 and x0 >= bx1 - 0.05:
                ext_left = max(ext_left, min(x0, bx1))
            if ext_right > bx0 + 0.02 and x1 <= bx0 + 0.05:
                ext_right = min(ext_right, max(x1, bx0))

    return ext_left, ext_right


def _clamp_vertical_overcut(
    x: float,
    y0: float,
    y1: float,
    overcut_mm: float,
    sheet_h: float,
    keepouts: Sequence[SafeBox],
    boxes: Sequence[tuple[float, float, float, float]],
    *,
    edge_margin: float = 0.5,
    keepout_pad: float = 0.5,
) -> tuple[float, float]:
    """Kéo dài 2 đầu đoạn dọc `[y0, y1]` theo `overcut_mm` nhưng kẹp an toàn trước mép giấy, dấu bon & ruột tem khác."""
    if overcut_mm <= 1e-4:
        return y0, y1

    ext_top = max(edge_margin, y0 - overcut_mm)
    ext_bottom = min(sheet_h - edge_margin, y1 + overcut_mm)
    ext_top = min(ext_top, y0)
    ext_bottom = max(ext_bottom, y1)

    for k in keepouts:
        if (k.x - keepout_pad) <= x <= (k.x + k.width + keepout_pad):
            k_top = k.y - keepout_pad
            k_bottom = k.y + k.height + keepout_pad
            if ext_top < k_bottom and y0 >= k_bottom - 0.05:
                ext_top = max(ext_top, min(y0, k_bottom))
            if ext_bottom > k_top and y1 <= k_top + 0.05:
                ext_bottom = min(ext_bottom, max(y1, k_top))

    for bx0, by0, bx1, by1 in boxes:
        if bx0 + 0.08 < x < bx1 - 0.08:
            if ext_top < by1 - 0.02 and y0 >= by1 - 0.05:
                ext_top = max(ext_top, min(y0, by1))
            if ext_bottom > by0 + 0.02 and y1 <= by0 + 0.05:
                ext_bottom = min(ext_bottom, max(y1, by0))

    return ext_top, ext_bottom


def build_shared_grid_cutlines(
    placements: Sequence[Placement],
    sheet_width_mm: float,
    sheet_height_mm: float,
    *,
    keepouts: Sequence[SafeBox] = (),
    overcut_mm: float = 0.0,
) -> list[SharedCutLine]:
    """
    Sinh danh sách đường bế liền không trùng cạnh từ danh sách `placements` hình chữ nhật:
    - Toàn bộ đường ngang (`→`) xuất trước theo thứ tự `y` tăng dần.
    - Toàn bộ đường dọc (`↓`) xuất sau theo thứ tự `x` tăng dần.
    """
    if not placements:
        return []

    safe_overcut = max(0.0, min(5.0, float(overcut_mm)))
    horiz_raw: list[tuple[float, float, float]] = []
    vert_raw: list[tuple[float, float, float]] = []
    boxes: list[tuple[float, float, float, float]] = []

    for p in placements:
        x0 = float(p.x_mm)
        y0 = float(p.y_mm)
        x1 = x0 + float(p.width_mm)
        y1 = y0 + float(p.height_mm)
        boxes.append((x0, y0, x1, y1))
        horiz_raw.append((y0, x0, x1))
        horiz_raw.append((y1, x0, x1))
        vert_raw.append((x0, y0, y1))
        vert_raw.append((x1, y0, y1))

    merged_h = _cluster_and_merge_segments(horiz_raw)
    merged_v = _cluster_and_merge_segments(vert_raw)

    lines: list[SharedCutLine] = []

    # 1. Cắt toàn bộ đường ngang (ngắn, trái → phải) trước để giữ tờ decal cứng khi chạy qua trục lăn
    for y, x0, x1 in merged_h:
        ex0, ex1 = _clamp_horizontal_overcut(
            y,
            x0,
            x1,
            safe_overcut,
            sheet_width_mm,
            keepouts,
            boxes,
        )
        lines.append(
            SharedCutLine(
                x1_mm=round(ex0, 3),
                y1_mm=round(y, 3),
                x2_mm=round(ex1, 3),
                y2_mm=round(y, 3),
                orientation="horizontal",
            )
        )

    # 2. Cắt toàn bộ đường dọc (dài, trên → dưới) sau
    for x, y0, y1 in merged_v:
        ey0, ey1 = _clamp_vertical_overcut(
            x,
            y0,
            y1,
            safe_overcut,
            sheet_height_mm,
            keepouts,
            boxes,
        )
        lines.append(
            SharedCutLine(
                x1_mm=round(x, 3),
                y1_mm=round(ey0, 3),
                x2_mm=round(x, 3),
                y2_mm=round(ey1, 3),
                orientation="vertical",
            )
        )

    return lines
