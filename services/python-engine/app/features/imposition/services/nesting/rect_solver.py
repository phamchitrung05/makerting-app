"""
Solver 1 — Bình tem Vuông / Chữ nhật (`rect_solver.py`).

So sánh 3 nhóm phương án:
1. `grid_0`: Lưới chuẩn giữ nguyên hướng `0°`.
2. `grid_90`: Lưới chuẩn xoay toàn bộ `90°` (khi `allow_rotation=True`).
3. `guillotine_2block`: Chia 2 khối Guillotine (khối chính + dải bù xoay `90°`
   theo cả chiều dọc lẫn chiều ngang) để tận dụng phần giấy thừa.
"""

from __future__ import annotations

import math

from app.features.imposition.services.nesting.models import LayoutCandidate, Placement, SafeBox

EPS = 1e-7


def _fit_count(avail: float, item_size: float, gap: float) -> int:
    if item_size <= 0 or avail + EPS < item_size:
        return 0
    step = item_size + gap
    if step <= EPS:
        return 0
    return int(math.floor((avail + gap + EPS) / step))


def _build_grid_placements(
    origin_x: float,
    origin_y: float,
    cols: int,
    rows: int,
    w: float,
    h: float,
    gap_x: float,
    gap_y: float,
    rotation_deg: float,
    row_offset: int = 0,
    col_offset: int = 0,
) -> list[Placement]:
    items: list[Placement] = []
    for r in range(rows):
        y = origin_y + r * (h + gap_y)
        for c in range(cols):
            x = origin_x + c * (w + gap_x)
            items.append(
                Placement(
                    x_mm=x,
                    y_mm=y,
                    width_mm=w,
                    height_mm=h,
                    rotation_deg=rotation_deg,
                    row=row_offset + r,
                    col=col_offset + c,
                )
            )
    return items


def solve_grid(
    safe: SafeBox,
    item_w: float,
    item_h: float,
    gap_x: float,
    gap_y: float,
    *,
    rotated: bool = False,
) -> LayoutCandidate:
    w, h = (item_h, item_w) if rotated else (item_w, item_h)
    rot = 90.0 if rotated else 0.0
    cols = _fit_count(safe.width, w, gap_x)
    rows = _fit_count(safe.height, h, gap_y)
    placements = _build_grid_placements(safe.x, safe.y, cols, rows, w, h, gap_x, gap_y, rot)
    return LayoutCandidate(
        strategy="grid_90" if rotated else "grid_0",
        placements=placements,
        priority=1 if rotated else 0,
    )


def solve_guillotine_2block(
    safe: SafeBox,
    item_w: float,
    item_h: float,
    gap_x: float,
    gap_y: float,
) -> LayoutCandidate:
    """Tìm phương án chia 2 khối (dọc & ngang) tối ưu nhất với 2 hướng `0°` và `90°`."""
    best_placements: list[Placement] = []

    # Nếu hình vuông (W ≈ H), xoay 90° không tạo khác biệt hình học
    if abs(item_w - item_h) <= 1e-4:
        base = solve_grid(safe, item_w, item_h, gap_x, gap_y, rotated=False)
        return LayoutCandidate(strategy="guillotine_2block", placements=base.placements, priority=2)

    orientations = [
        (item_w, item_h, 0.0, item_h, item_w, 90.0),
        (item_h, item_w, 90.0, item_w, item_h, 0.0),
    ]

    for w1, h1, rot1, w2, h2, rot2 in orientations:
        # 1) Cắt dọc: Khối trái (c1 cột hướng 1) + dải phải (c2 cột hướng 2)
        max_c1 = _fit_count(safe.width, w1, gap_x)
        r1_full = _fit_count(safe.height, h1, gap_y)
        r2_full = _fit_count(safe.height, h2, gap_y)

        if r1_full > 0 and r2_full > 0:
            for c1 in range(1, max_c1 + 1):
                used_w1 = c1 * w1 + (c1 - 1) * gap_x
                rem_w = safe.width - used_w1 - gap_x
                c2 = _fit_count(rem_w, w2, gap_x)
                total = c1 * r1_full + c2 * r2_full
                if c2 > 0 and total > len(best_placements):
                    left_block = _build_grid_placements(
                        safe.x, safe.y, c1, r1_full, w1, h1, gap_x, gap_y, rot1
                    )
                    right_block = _build_grid_placements(
                        safe.x + used_w1 + gap_x,
                        safe.y,
                        c2,
                        r2_full,
                        w2,
                        h2,
                        gap_x,
                        gap_y,
                        rot2,
                        col_offset=c1,
                    )
                    best_placements = left_block + right_block

        # 2) Cắt ngang: Khối trên (r1 hàng hướng 1) + dải dưới (r2 hàng hướng 2)
        max_r1 = _fit_count(safe.height, h1, gap_y)
        c1_full = _fit_count(safe.width, w1, gap_x)
        c2_full = _fit_count(safe.width, w2, gap_x)

        if c1_full > 0 and c2_full > 0:
            for r1 in range(1, max_r1 + 1):
                used_h1 = r1 * h1 + (r1 - 1) * gap_y
                rem_h = safe.height - used_h1 - gap_y
                r2 = _fit_count(rem_h, h2, gap_y)
                total = c1_full * r1 + c2_full * r2
                if r2 > 0 and total > len(best_placements):
                    top_block = _build_grid_placements(
                        safe.x, safe.y, c1_full, r1, w1, h1, gap_x, gap_y, rot1
                    )
                    bottom_block = _build_grid_placements(
                        safe.x,
                        safe.y + used_h1 + gap_y,
                        c2_full,
                        r2,
                        w2,
                        h2,
                        gap_x,
                        gap_y,
                        rot2,
                        row_offset=r1,
                    )
                    best_placements = top_block + bottom_block

    return LayoutCandidate(
        strategy="guillotine_2block",
        placements=best_placements,
        priority=2,
    )


def generate_rect_candidates(
    safe: SafeBox,
    item_w: float,
    item_h: float,
    gap_x: float,
    gap_y: float,
    *,
    allow_rotation: bool = True,
    allow_guillotine: bool = True,
) -> list[LayoutCandidate]:
    candidates = [solve_grid(safe, item_w, item_h, gap_x, gap_y, rotated=False)]

    if allow_rotation:
        candidates.append(solve_grid(safe, item_w, item_h, gap_x, gap_y, rotated=True))
        if allow_guillotine:
            g2 = solve_guillotine_2block(safe, item_w, item_h, gap_x, gap_y)
            if g2.count > 0:
                candidates.append(g2)

    return candidates
