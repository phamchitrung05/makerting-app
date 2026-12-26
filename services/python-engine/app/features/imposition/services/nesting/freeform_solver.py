"""
Solver 3 — Bình tem Die-cut tự do (`freeform_solver.py`):
Quét góc xoay tối ưu min-bbox + Ghép cặp đối đầu `180°` (*Pairwise Complementary Nesting*).

Với các hình bất đối xứng (tam giác, hình chữ L, chai lọ, nhân vật đầu to chân nhỏ...),
xoay 1 con `180°` lồng vào khoảng khuyết của con kia bằng kiểm tra va chạm chính xác
`pyclipper` giúp tăng 15–45% số con/tờ so với xếp hộp bao thông thường.
"""

from __future__ import annotations

from functools import lru_cache
import math

import numpy as np
import pyclipper

from app.features.imposition.services.nesting.models import LayoutCandidate, Placement, SafeBox
from app.features.imposition.services.nesting.rect_solver import generate_rect_candidates

CLIPPER_SCALE = 1000.0


def _rotate_polygon(pts: np.ndarray, angle_deg: float) -> np.ndarray:
    rad = math.radians(angle_deg)
    c, s = math.cos(rad), math.sin(rad)
    rot = np.array([[c, -s], [s, c]], dtype=np.float64)
    out = pts @ rot.T
    out[:, 0] -= float(out[:, 0].min())
    out[:, 1] -= float(out[:, 1].min())
    return out


def _bbox_size(pts: np.ndarray) -> tuple[float, float]:
    return float(pts[:, 0].max() - pts[:, 0].min()), float(pts[:, 1].max() - pts[:, 1].min())


def normalize_freeform_polygon(
    polygon_mm: list[list[float]],
    min_width_mm: float = 0.0,
    min_height_mm: float = 0.0,
) -> tuple[np.ndarray, float, float] | None:
    """Chuẩn hóa đa giác về gốc `(0, 0)` và bảo đảm hộp bao tối thiểu bằng `(min_width_mm, min_height_mm)`."""
    pts = np.asarray(polygon_mm, dtype=np.float64)
    if pts.ndim != 2 or pts.shape[1] != 2 or len(pts) < 3:
        return None

    pts = pts.copy()
    pts[:, 0] -= float(pts[:, 0].min())
    pts[:, 1] -= float(pts[:, 1].min())
    w0, h0 = _bbox_size(pts)
    if w0 <= 1e-3 or h0 <= 1e-3:
        return None

    if min_width_mm > w0 + 1e-3:
        pts[:, 0] *= min_width_mm / w0
        w0 = float(min_width_mm)
    if min_height_mm > h0 + 1e-3:
        pts[:, 1] *= min_height_mm / h0
        h0 = float(min_height_mm)

    return pts, w0, h0


def _inflate_polygon(pts: np.ndarray, pad: float, *, join_round: bool = False) -> list[list[int]]:
    scaled = [[int(round(float(x) * CLIPPER_SCALE)), int(round(float(y) * CLIPPER_SCALE))] for x, y in pts]
    if pyclipper.Area(scaled) < 0:
        scaled.reverse()
    if pad <= 1e-4:
        return scaled
    pco = pyclipper.PyclipperOffset(arc_tolerance=0.1 * CLIPPER_SCALE)
    join_type = pyclipper.JT_ROUND if join_round else pyclipper.JT_MITER
    pco.AddPath(scaled, join_type, pyclipper.ET_CLOSEDPOLYGON)
    res = pco.Execute(pad * CLIPPER_SCALE)
    return res[0] if res else scaled


def _polygons_overlap(poly_a: list[list[int]], poly_b: list[list[int]], dx_mm: float, dy_mm: float) -> bool:
    dx_u = int(round(dx_mm * CLIPPER_SCALE))
    dy_u = int(round(dy_mm * CLIPPER_SCALE))
    shifted_b = [[p[0] + dx_u, p[1] + dy_u] for p in poly_b]
    pc = pyclipper.Pyclipper()
    pc.AddPath(poly_a, pyclipper.PT_SUBJECT, True)
    pc.AddPath(shifted_b, pyclipper.PT_CLIP, True)
    inter = pc.Execute(pyclipper.CT_INTERSECTION, pyclipper.PFT_NONZERO, pyclipper.PFT_NONZERO)
    if not inter:
        return False
    return any(abs(pyclipper.Area(path)) > (0.01 * CLIPPER_SCALE * CLIPPER_SCALE) for path in inter)


@lru_cache(maxsize=256)
def _find_tightest_pair_180_cached(
    poly_key: tuple[tuple[float, float], ...],
    gap_x: float,
    gap_y: float,
) -> tuple[float, float, float, float]:
    poly_0 = np.asarray(poly_key, dtype=np.float64)
    w0, h0 = _bbox_size(poly_0)
    poly_180 = _rotate_polygon(poly_0, 180.0)

    half_gap = max(gap_x, gap_y) * 0.5
    inflated_0 = _inflate_polygon(poly_0, half_gap)
    inflated_180 = _inflate_polygon(poly_180, half_gap)

    best_area = (2.0 * w0 + gap_x) * h0
    best_cfg = (w0 + gap_x, 0.0, 2.0 * w0 + gap_x, h0)

    for y_shift in (0.0, h0 * 0.12, -h0 * 0.12):
        lo, hi = 0.0, w0 + gap_x
        if not _polygons_overlap(inflated_0, inflated_180, hi, y_shift):
            for _ in range(11):
                mid = (lo + hi) * 0.5
                if _polygons_overlap(inflated_0, inflated_180, mid, y_shift):
                    lo = mid
                else:
                    hi = mid
            dx = hi
            min_x = min(0.0, dx)
            max_x = max(w0, dx + w0)
            min_y = min(0.0, y_shift)
            max_y = max(h0, y_shift + h0)
            pw, ph = max_x - min_x, max_y - min_y
            if pw * ph < best_area:
                best_area = pw * ph
                best_cfg = (dx - min_x, y_shift - min_y, pw, ph)

    for x_shift in (0.0, w0 * 0.12, -w0 * 0.12):
        lo, hi = 0.0, h0 + gap_y
        if not _polygons_overlap(inflated_0, inflated_180, x_shift, hi):
            for _ in range(11):
                mid = (lo + hi) * 0.5
                if _polygons_overlap(inflated_0, inflated_180, x_shift, mid):
                    lo = mid
                else:
                    hi = mid
            dy = hi
            min_x = min(0.0, x_shift)
            max_x = max(w0, x_shift + w0)
            min_y = min(0.0, dy)
            max_y = max(h0, dy + h0)
            pw, ph = max_x - min_x, max_y - min_y
            if pw * ph < best_area:
                best_area = pw * ph
                best_cfg = (x_shift - min_x, dy - min_y, pw, ph)

    return best_cfg


def _find_tightest_pair_180(
    poly_0: np.ndarray,
    gap_x: float,
    gap_y: float,
) -> tuple[float, float, float, float]:
    """
    Tìm vị trí `(dx, dy)` lồng sát nhất của bản xoay `180°` so với bản `0°` mà vẫn giữ
    tối thiểu khoảng hở `gap` (có cache theo biên dạng để tái sử dụng tức thì giữa `outer` & `inner_boxes`).
    """
    poly_key = tuple((round(float(x), 3), round(float(y), 3)) for x, y in poly_0)
    return _find_tightest_pair_180_cached(poly_key, round(gap_x, 4), round(gap_y, 4))


def _stagger_pitch_freeform(
    inf_even: list[list[int]],
    inf_odd: list[list[int]],
    pp: float,
    ss: float,
    *,
    vertical_stagger: bool,
    flip_odd_180: bool,
) -> float | None:
    """
    Tìm bước hàng/cột so le nhỏ nhất `ps ∈ [ss/2, ss]` sao cho hàng/cột lẻ dịch `+pp/2`
    tuyệt đối không chạm 2 hàng/cột chẵn kề bên (kiểm tra va chạm chính xác bằng `pyclipper`).
    """
    shift = pp * 0.5

    def _collides(step_s: float) -> bool:
        if not vertical_stagger:
            if _polygons_overlap(inf_even, inf_odd, shift, step_s):
                return True
            if _polygons_overlap(inf_even, inf_odd, shift - pp, step_s):
                return True
            if flip_odd_180:
                if _polygons_overlap(inf_odd, inf_even, -shift, step_s):
                    return True
                if _polygons_overlap(inf_odd, inf_even, pp - shift, step_s):
                    return True
            return False

        if _polygons_overlap(inf_even, inf_odd, step_s, shift):
            return True
        if _polygons_overlap(inf_even, inf_odd, step_s, shift - pp):
            return True
        if flip_odd_180:
            if _polygons_overlap(inf_odd, inf_even, step_s, -shift):
                return True
            if _polygons_overlap(inf_odd, inf_even, step_s, pp - shift):
                return True
        return False

    lo = ss * 0.5
    hi = ss
    if _collides(hi):
        return None
    if not _collides(lo):
        return lo + 0.02

    for _ in range(13):
        mid = (lo + hi) * 0.5
        if _collides(mid):
            lo = mid
        else:
            hi = mid

    # Nếu không lồng được sâu hơn lưới vuông tối thiểu 0.05 mm thì bỏ qua
    if hi >= ss - 0.05:
        return None
    return min(ss, hi + 0.02)


@lru_cache(maxsize=512)
def _inflated_pair_cached(
    poly_key: tuple[tuple[float, float], ...],
    half_gap: float,
    flip_odd_180: bool,
) -> tuple[list[list[int]], list[list[int]]]:
    poly_base = np.asarray(poly_key, dtype=np.float64)
    inf_even = _inflate_polygon(poly_base, half_gap, join_round=True)
    inf_odd = (
        _inflate_polygon(_rotate_polygon(poly_base, 180.0), half_gap, join_round=True)
        if flip_odd_180
        else inf_even
    )
    return inf_even, inf_odd


@lru_cache(maxsize=1024)
def _stagger_pitch_cached(
    poly_key: tuple[tuple[float, float], ...],
    half_gap: float,
    pp_centi: int,
    ss_centi: int,
    vertical_stagger: bool,
    flip_odd_180: bool,
) -> float | None:
    inf_even, inf_odd = _inflated_pair_cached(poly_key, half_gap, flip_odd_180)
    return _stagger_pitch_freeform(
        inf_even,
        inf_odd,
        pp_centi * 0.01,
        ss_centi * 0.01,
        vertical_stagger=vertical_stagger,
        flip_odd_180=flip_odd_180,
    )


def _solve_freeform_staggered(
    safe: SafeBox,
    poly_base: np.ndarray,
    bw: float,
    bh: float,
    gap_x: float,
    gap_y: float,
    *,
    vertical_stagger: bool,
    base_angle: float,
    flip_odd_180: bool,
) -> list[Placement]:
    """Xếp so le kiểu tổ ong (ngang hoặc dọc) cho đa giác bất kỳ (tròn, elip, mây, sao, mascot...)."""
    if not vertical_stagger:
        avail_p, avail_s = safe.width, safe.height
        dp, ds = bw, bh
        sp, ss = bw + gap_x, bh + gap_y
    else:
        avail_p, avail_s = safe.height, safe.width
        dp, ds = bh, bw
        sp, ss = bh + gap_y, bw + gap_x

    eps = 1e-7
    if avail_p + eps < dp or avail_s + eps < ds:
        return []

    max_k = int(math.floor((avail_p + (sp - dp) + eps) / sp))
    if max_k <= 0:
        return []

    half_gap = round(max(gap_x, gap_y) * 0.5, 4)
    poly_key = tuple((round(float(x), 3), round(float(y), 3)) for x, y in poly_base)
    ss_centi = int(round(ss * 100.0))

    best_count = 0
    best_cfg: tuple[int, int, int, float, float] | None = None

    def _get_ps(pp_val: float) -> float | None:
        return _stagger_pitch_cached(
            poly_key,
            half_gap,
            int(round(pp_val * 100.0)),
            ss_centi,
            vertical_stagger,
            flip_odd_180,
        )

    even_options = [max_k, max_k - 1] if max_k > 1 else [1]
    for k_even in even_options:
        denom = (max_k - 0.5) if k_even == max_k else (max_k - 1.0)
        pp_max = sp if denom <= 0 else (avail_p - dp) / denom
        if pp_max + eps < sp:
            continue

        pp_candidates = [sp]
        if pp_max > sp + 0.5:
            pp_candidates.append(min(pp_max, sp * 1.35))

        for pp in pp_candidates:
            ps = _get_ps(pp)
            if ps is None or ps <= eps:
                continue
            lines = 1 + int(math.floor((avail_s - ds + eps) / ps))
            odd_lines = (lines + 1) // 2
            even_lines = lines // 2
            total = odd_lines * max_k + even_lines * k_even
            if total > best_count:
                best_count = total
                best_cfg = (max_k, k_even, lines, pp, ps)

    if best_cfg is None:
        return []

    k_odd, k_even, lines, pp, ps = best_cfg
    odd_angle = (base_angle + 180.0) % 360.0 if flip_odd_180 else base_angle
    placements: list[Placement] = []

    for line_idx in range(lines):
        is_shifted = (line_idx % 2) == 1
        count_in_line = k_even if is_shifted else k_odd
        shift = (pp * 0.5) if is_shifted else 0.0
        s_pos = line_idx * ps
        rot = odd_angle if is_shifted else base_angle

        for pos_idx in range(count_in_line):
            p_pos = shift + pos_idx * pp
            if not vertical_stagger:
                x, y = safe.x + p_pos, safe.y + s_pos
                row, col = line_idx, pos_idx
            else:
                x, y = safe.x + s_pos, safe.y + p_pos
                row, col = pos_idx, line_idx

            placements.append(
                Placement(
                    x_mm=x,
                    y_mm=y,
                    width_mm=bw,
                    height_mm=bh,
                    rotation_deg=rot,
                    row=row,
                    col=col,
                )
            )

    return placements


def generate_freeform_candidates(
    safe: SafeBox,
    polygon_mm: list[list[float]],
    gap_x: float,
    gap_y: float,
    *,
    allow_rotation: bool = True,
    min_width_mm: float = 0.0,
    min_height_mm: float = 0.0,
) -> list[LayoutCandidate]:
    """
    Sinh ứng viên cho tem Die-cut tự do (`Bế theo viền`):
    - `grid_0` / `grid_90` / `guillotine_2block` trên hộp bao chuẩn.
    - `honeycomb_h` / `honeycomb_v`: xếp so le đa giác (hỗ trợ cả `0°`/`90°` & đảo đầu `180°` hàng lẻ).
    - `freeform_pair_180`: ghép cặp đối đầu `180°` rồi xếp lưới (hỗ trợ cả xoay cụm `90°`).
    - Luôn bảo đảm hộp bao đa giác không nhỏ hơn `(min_width_mm, min_height_mm)` (vỏ hình in khi offset âm).
    """
    norm = normalize_freeform_polygon(polygon_mm, min_width_mm=min_width_mm, min_height_mm=min_height_mm)
    if norm is None:
        return []
    pts, w0, h0 = norm

    candidates = generate_rect_candidates(
        safe,
        w0,
        h0,
        gap_x,
        gap_y,
        allow_rotation=allow_rotation,
        allow_guillotine=True,
    )

    # Xếp so le đa giác (ngang & dọc) — giúp tem tròn/elip/bo tròn/mây/mascot ở chế độ `Bế theo viền`
    # đạt tối ưu tương đương tổ ong mà không bao giờ chồng đè biên dạng thật.
    angles = (0.0,) if (not allow_rotation or abs(w0 - h0) <= 1e-3) else (0.0, 90.0)
    flip_modes = (False, True) if allow_rotation else (False,)

    for strategy_name, v_stagger, prio in (("honeycomb_h", False, 1), ("honeycomb_v", True, 2)):
        best_stagger: list[Placement] = []
        for base_angle in angles:
            poly_base = _rotate_polygon(pts, base_angle) if base_angle != 0.0 else pts
            bw, bh = _bbox_size(poly_base)
            for flip_odd in flip_modes:
                pl = _solve_freeform_staggered(
                    safe,
                    poly_base,
                    bw,
                    bh,
                    gap_x,
                    gap_y,
                    vertical_stagger=v_stagger,
                    base_angle=base_angle,
                    flip_odd_180=flip_odd,
                )
                if len(pl) > len(best_stagger):
                    best_stagger = pl
        if best_stagger:
            candidates.append(
                LayoutCandidate(
                    strategy=strategy_name,
                    placements=best_stagger,
                    priority=prio,
                )
            )

    if not allow_rotation:
        return candidates

    best_pair_placements: list[Placement] = []

    for base_angle in (0.0, 90.0):
        poly_base = _rotate_polygon(pts, base_angle)
        bw, bh = _bbox_size(poly_base)
        dx_2, dy_2, pair_w, pair_h = _find_tightest_pair_180(poly_base, gap_x, gap_y)

        # Kiểm tra nếu cụm đôi có tiết kiệm diện tích so với 2 hộp tách rời
        pair_cols = int(math.floor((safe.width + gap_x + 1e-7) / (pair_w + gap_x)))
        pair_rows = int(math.floor((safe.height + gap_y + 1e-7) / (pair_h + gap_y)))
        if pair_cols <= 0 or pair_rows <= 0:
            continue

        # Bù vị trí của bản 0° nếu bản 180° có offset âm trước khi chuẩn hóa
        # Trong _find_tightest_pair_180: nếu dx_2 >= 0 & dy_2 >= 0 thì bản 1 nằm tại (0, 0) khi dx_2 <= pair_w - bw
        x1_local = max(0.0, pair_w - bw - dx_2) if dx_2 + bw > pair_w + 1e-4 else 0.0
        y1_local = max(0.0, pair_h - bh - dy_2) if dy_2 + bh > pair_h + 1e-4 else 0.0
        x2_local = min(pair_w - bw, dx_2)
        y2_local = min(pair_h - bh, dy_2)

        expanded: list[Placement] = []
        for r in range(pair_rows):
            py = safe.y + r * (pair_h + gap_y)
            for c in range(pair_cols):
                px = safe.x + c * (pair_w + gap_x)
                expanded.append(
                    Placement(
                        x_mm=px + x1_local,
                        y_mm=py + y1_local,
                        width_mm=bw,
                        height_mm=bh,
                        rotation_deg=base_angle,
                        row=r,
                        col=c * 2,
                    )
                )
                expanded.append(
                    Placement(
                        x_mm=px + x2_local,
                        y_mm=py + y2_local,
                        width_mm=bw,
                        height_mm=bh,
                        rotation_deg=(base_angle + 180.0) % 360.0,
                        row=r,
                        col=c * 2 + 1,
                    )
                )

        if len(expanded) > len(best_pair_placements):
            best_pair_placements = expanded

    if best_pair_placements:
        candidates.append(
            LayoutCandidate(
                strategy="freeform_pair_180",
                placements=best_pair_placements,
                priority=3,
            )
        )

    return candidates
