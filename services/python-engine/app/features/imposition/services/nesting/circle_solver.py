"""
Solver 2 — Bình tem Tròn / Elip (`circle_solver.py`).

Chạy đầy đủ 4 nhóm chiến lược và tự chọn phương án cho số con/tờ cao nhất:
1. `circle_grid`: Lưới vuông chuẩn (0° và 90° nếu là elip).
2. `honeycomb_h`: Tổ ong so le hàng ngang 60° (k / k-1 hoặc k / k).
3. `honeycomb_v`: Tổ ong so le cột dọc 90°.
4. `honeycomb_var_h` & `honeycomb_var_v`: **Variable-Pitch Honeycomb** — tận dụng khoảng
   dư theo trục chính để giãn nhẹ bước ngang/dọc, kéo giảm khoảng cách hàng/cột chéo
   nhằm ép thêm hàng/cột mới mà vẫn bảo đảm tuyệt đối khoảng hở `>= gap` giữa mọi cặp tem
   (cùng hàng, chéo hàng kề và cách 2 hàng).
"""

from __future__ import annotations

import math

from app.features.imposition.services.nesting.models import LayoutCandidate, Placement, SafeBox
from app.features.imposition.services.nesting.rect_solver import solve_grid

EPS = 1e-7
SQRT3_HALF = math.sqrt(3.0) * 0.5


def _min_secondary_pitch(primary_pitch: float, sp: float, ss: float) -> float:
    """
    Khoảng cách tối thiểu giữa 2 hàng/cột so le liên tiếp cho elip (hoặc hình tròn `sp == ss`):
    - Không chạm tem chéo hàng kề: `(primary_pitch / (2 * sp))^2 + (py / ss)^2 >= 1`
    - Không chạm tem cùng cột cách 2 hàng: `2 * py >= ss` ⇒ `py >= ss / 2`
    """
    ratio = primary_pitch / (2.0 * sp)
    diag_term = 0.0 if ratio >= 1.0 else ss * math.sqrt(max(0.0, 1.0 - ratio * ratio))
    return max(ss * 0.5, diag_term)


def _solve_staggered_1d(
    safe: SafeBox,
    w: float,
    h: float,
    gap_x: float,
    gap_y: float,
    *,
    vertical_stagger: bool,
    variable_pitch: bool,
    rotation_deg: float,
) -> list[Placement]:
    """
    Giải tổng quát xếp tổ ong cho trục chính (ngang nếu `vertical_stagger=False`,
    dọc nếu `vertical_stagger=True`) kèm tùy chọn Variable-Pitch.
    """
    if not vertical_stagger:
        avail_p, avail_s = safe.width, safe.height
        dp, ds = w, h
        sp, ss = w + gap_x, h + gap_y
    else:
        avail_p, avail_s = safe.height, safe.width
        dp, ds = h, w
        sp, ss = h + gap_y, w + gap_x

    if avail_p + EPS < dp or avail_s + EPS < ds:
        return []

    max_k = int(math.floor((avail_p + (sp - dp) + EPS) / sp))
    if max_k <= 0:
        return []

    best_count = 0
    best_cfg: tuple[int, int, int, float, float] | None = None  # (k_odd, k_even, lines, pp, ps)

    # Trong chế độ cố định chỉ kiểm tra k = max_k; chế độ Variable-Pitch thử từ max_k giảm dần
    k_candidates = range(max_k, 0, -1) if variable_pitch else [max_k]

    for k_odd in k_candidates:
        even_options = [k_odd, k_odd - 1] if k_odd > 1 else [1]
        for k_even in even_options:
            if k_even == k_odd:
                # Hàng chẵn dịch +pp/2 vẫn có k_odd con ⇒ cần dp + (k_odd - 0.5)*pp <= avail_p
                denom = k_odd - 0.5
            else:
                # Hàng chẵn có k_odd - 1 con nằm lọt giữa ⇒ chỉ bị chặn bởi hàng lẻ
                denom = k_odd - 1.0

            if denom <= 0:
                pp_max = sp
            else:
                pp_max = (avail_p - dp) / denom

            if pp_max + EPS < sp:
                continue

            if not variable_pitch:
                pp = sp
                ps = _min_secondary_pitch(pp, sp, ss)
            else:
                # Giãn tối đa tới giới hạn hữu ích sqrt(3) * sp để ép tối đa số hàng/cột
                pp_opt = min(pp_max, math.sqrt(3.0) * sp)
                ps_min = _min_secondary_pitch(pp_opt, sp, ss)
                if ps_min <= EPS:
                    continue
                lines_max = 1 + int(math.floor((avail_s - ds + EPS) / ps_min))
                # Sau khi biết số hàng tối đa `lines_max`, thu gọn pp về mức chặt nhất vẫn đạt đủ `lines_max`
                if lines_max <= 1:
                    pp = sp
                    ps = ss
                else:
                    ps_needed = (avail_s - ds) / (lines_max - 1)
                    ps_std = _min_secondary_pitch(sp, sp, ss)
                    if ps_std <= ps_needed + EPS:
                        pp = sp
                        ps = ps_std
                    else:
                        # Giải ngược pp nhỏ nhất để _min_secondary_pitch(pp) <= ps_needed
                        ps = max(ps_min, min(ps_needed, ss))
                        ratio_s = min(1.0, ps / ss)
                        pp_req = 2.0 * sp * math.sqrt(max(0.0, 1.0 - ratio_s * ratio_s))
                        pp = min(pp_max, max(sp, pp_req + 1e-6))
                        ps = _min_secondary_pitch(pp, sp, ss)

            lines = 1 + int(math.floor((avail_s - ds + EPS) / ps)) if ps > EPS else 1
            odd_lines = (lines + 1) // 2
            even_lines = lines // 2
            total = odd_lines * k_odd + even_lines * k_even

            if total > best_count:
                best_count = total
                best_cfg = (k_odd, k_even, lines, pp, ps)

    if best_cfg is None:
        return []

    k_odd, k_even, lines, pp, ps = best_cfg
    placements: list[Placement] = []

    for line_idx in range(lines):
        is_even = (line_idx % 2) == 1
        count_in_line = k_even if is_even else k_odd
        shift = (pp * 0.5) if is_even else 0.0
        s_pos = line_idx * ps

        for pos_idx in range(count_in_line):
            p_pos = shift + pos_idx * pp
            if not vertical_stagger:
                x = safe.x + p_pos
                y = safe.y + s_pos
                row, col = line_idx, pos_idx
            else:
                x = safe.x + s_pos
                y = safe.y + p_pos
                row, col = pos_idx, line_idx

            placements.append(
                Placement(
                    x_mm=x,
                    y_mm=y,
                    width_mm=w,
                    height_mm=h,
                    rotation_deg=rotation_deg,
                    row=row,
                    col=col,
                )
            )

    return placements


def generate_circle_candidates(
    safe: SafeBox,
    item_w: float,
    item_h: float,
    gap_x: float,
    gap_y: float,
    *,
    allow_rotation: bool = True,
) -> list[LayoutCandidate]:
    """Sinh đầy đủ ứng viên cho hình tròn / elip: Grid, Honeycomb ngang/dọc & Variable-Pitch."""
    is_circle = abs(item_w - item_h) <= 1e-4
    orientations = [(item_w, item_h, 0.0)]
    if allow_rotation and not is_circle:
        orientations.append((item_h, item_w, 90.0))

    # 1. Lưới vuông
    best_grid = solve_grid(safe, item_w, item_h, gap_x, gap_y, rotated=False)
    if allow_rotation and not is_circle:
        grid_90 = solve_grid(safe, item_w, item_h, gap_x, gap_y, rotated=True)
        if grid_90.count > best_grid.count:
            best_grid = grid_90

    candidates: list[LayoutCandidate] = [
        LayoutCandidate(strategy="circle_grid", placements=best_grid.placements, priority=0)
    ]

    # 2..5. Honeycomb ngang/dọc + Variable-Pitch ngang/dọc
    specs = [
        ("honeycomb_h", False, False, 1),
        ("honeycomb_v", True, False, 2),
        ("honeycomb_var_h", False, True, 3),
        ("honeycomb_var_v", True, True, 4),
    ]

    for name, v_stagger, var_pitch, prio in specs:
        best_pl: list[Placement] = []
        for w, h, rot in orientations:
            pl = _solve_staggered_1d(
                safe,
                w,
                h,
                gap_x,
                gap_y,
                vertical_stagger=v_stagger,
                variable_pitch=var_pitch,
                rotation_deg=rot,
            )
            if len(pl) > len(best_pl):
                best_pl = pl
        candidates.append(LayoutCandidate(strategy=name, placements=best_pl, priority=prio))

    return candidates
