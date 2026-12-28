"""
Chuẩn hóa chiều vòng cắt & điểm hạ dao mượt cho máy bế drag-knife (`cut_path_normalizer.py`).

Giải quyết triệt để lỗi lủng lỗ / khựng dao khi bình cặp đối đầu `0° / 180°` (hoặc `90° / 270°`):
1. Đưa toàn bộ đường bế kín (sau khi xoay lên tọa độ mặt tờ giấy) về **cùng 1 chiều vòng cắt
   thuận chiều kim đồng hồ (CW)** trên mặt giấy.
2. Dời điểm hạ dao / nhấc dao (start/end seam) về **giữa đoạn mượt nhất có tiếp tuyến xuôi đúng
   1 hướng kéo dao duy nhất trên toàn tờ** (vd luôn chạy trái → phải `→` với tem ngang, hoặc
   trên → dưới `↓` với tem dọc) bằng phép tách đường cong **De Casteljau chính xác toán học**.
3. Bảo toàn **100% hình dạng đường bế (sai số 0 mm)**, áp dụng đồng bộ cho cả
   PDF (`Cut Layer`), Illustrator native (`Cut Layer`), `.PLT` và `.SVG`.
"""

from __future__ import annotations

from dataclasses import dataclass
import math

from app.features.imposition.schemas.export import ExportSheetItemSpec
from app.features.imposition.schemas.item import BezierSubpathOut
from app.features.imposition.schemas.layout import PlacementOut

Point2D = tuple[float, float]
CubicSeg = tuple[Point2D, Point2D, Point2D, Point2D]


@dataclass(frozen=True)
class NormalizedCutSubpath:
    start: Point2D
    segments: list[CubicSeg]
    closed: bool


def transform_local_point_mm(
    lx: float,
    ly: float,
    local_w: float,
    local_h: float,
    placement: PlacementOut,
) -> Point2D:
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


def resolve_sheet_cut_direction(sheet: ExportSheetItemSpec) -> Point2D:
    """
    Chọn 1 hướng kéo dao chuẩn duy nhất cho toàn bộ các con tem trên 1 mặt tờ giấy
    (hệ trục top-left: `+X` sang phải, `+Y` xuống dưới):
    - Tem ngang / vuông (`width >= 0.9 * height`): chạy từ trái → phải `(1.0, 0.0)` ở cạnh trên.
    - Tem đứng cao (`height > width / 0.9`): chạy từ trên → dưới `(0.0, 1.0)` ở cạnh phải.
    """
    if not sheet.placements:
        return (1.0, 0.0) if sheet.cut_width_mm >= sheet.cut_height_mm * 0.9 else (0.0, 1.0)

    avg_w = sum(p.width_mm for p in sheet.placements) / len(sheet.placements)
    avg_h = sum(p.height_mm for p in sheet.placements) / len(sheet.placements)
    if avg_w >= avg_h * 0.9:
        return (1.0, 0.0)
    return (0.0, 1.0)


def _lerp(a: Point2D, b: Point2D, t: float) -> Point2D:
    return (a[0] + (b[0] - a[0]) * t, a[1] + (b[1] - a[1]) * t)


def _eval_cubic(seg: CubicSeg, t: float) -> Point2D:
    p0, c1, c2, p3 = seg
    mt = 1.0 - t
    mt2 = mt * mt
    t2 = t * t
    return (
        mt2 * mt * p0[0] + 3.0 * mt2 * t * c1[0] + 3.0 * mt * t2 * c2[0] + t2 * t * p3[0],
        mt2 * mt * p0[1] + 3.0 * mt2 * t * c1[1] + 3.0 * mt * t2 * c2[1] + t2 * t * p3[1],
    )


def _cubic_derivative_and_curvature(seg: CubicSeg, t: float) -> tuple[float, float, float, float]:
    """Trả về `(tx, ty, speed, curvature)` tại tham số `t` của cung Cubic Bezier."""
    p0, c1, c2, p3 = seg
    mt = 1.0 - t
    dx = (
        3.0 * mt * mt * (c1[0] - p0[0])
        + 6.0 * mt * t * (c2[0] - c1[0])
        + 3.0 * t * t * (p3[0] - c2[0])
    )
    dy = (
        3.0 * mt * mt * (c1[1] - p0[1])
        + 6.0 * mt * t * (c2[1] - c1[1])
        + 3.0 * t * t * (p3[1] - c2[1])
    )
    speed = math.hypot(dx, dy)
    if speed < 1e-7:
        return 0.0, 0.0, 0.0, float("inf")

    ddx = 6.0 * mt * (c2[0] - 2.0 * c1[0] + p0[0]) + 6.0 * t * (p3[0] - 2.0 * c2[0] + c1[0])
    ddy = 6.0 * mt * (c2[1] - 2.0 * c1[1] + p0[1]) + 6.0 * t * (p3[1] - 2.0 * c2[1] + c1[1])
    curvature = abs(dx * ddy - dy * ddx) / (speed**3)
    return dx / speed, dy / speed, speed, curvature


def _segment_arc_length(seg: CubicSeg, steps: int = 6) -> float:
    prev = seg[0]
    total = 0.0
    for k in range(1, steps + 1):
        pt = _eval_cubic(seg, k / float(steps))
        total += math.hypot(pt[0] - prev[0], pt[1] - prev[1])
        prev = pt
    return total


def _split_cubic_de_casteljau(seg: CubicSeg, t: float) -> tuple[CubicSeg, CubicSeg]:
    """Tách chính xác 1 cung Cubic Bezier tại tham số `t ∈ (0, 1)` thành 2 cung con `(left, right)`."""
    p0, c1, c2, p3 = seg
    p01 = _lerp(p0, c1, t)
    p12 = _lerp(c1, c2, t)
    p23 = _lerp(c2, p3, t)
    p012 = _lerp(p01, p12, t)
    p123 = _lerp(p12, p23, t)
    mid = _lerp(p012, p123, t)
    return (p0, p01, p012, mid), (mid, p123, p23, p3)


def _signed_area_top_left(segs: list[CubicSeg]) -> float:
    """
    Tính 2× diện tích có hướng của đường cong kín trong hệ trục top-left (`+X` phải, `+Y` xuống):
    - `> 0`: thuận chiều kim đồng hồ (CW) trên mặt tờ giấy.
    - `< 0`: ngược chiều kim đồng hồ (CCW) trên mặt tờ giấy.
    """
    pts: list[Point2D] = []
    for seg in segs:
        for k in range(6):
            pts.append(_eval_cubic(seg, k / 6.0))
    if len(pts) < 3:
        return 0.0
    area2 = 0.0
    n = len(pts)
    for i in range(n):
        x1, y1 = pts[i]
        x2, y2 = pts[(i + 1) % n]
        area2 += x1 * y2 - x2 * y1
    return area2


def _reverse_closed_segments(segs: list[CubicSeg]) -> list[CubicSeg]:
    return [(p3, c2, c1, p0) for (p0, c1, c2, p3) in reversed(segs)]


def _make_line_cubic(a: Point2D, b: Point2D) -> CubicSeg:
    return (a, _lerp(a, b, 1.0 / 3.0), _lerp(a, b, 2.0 / 3.0), b)


def transform_and_normalize_subpath(
    sp: BezierSubpathOut,
    cut_width_mm: float,
    cut_height_mm: float,
    placement: PlacementOut,
    target_dir: Point2D = (1.0, 0.0),
) -> NormalizedCutSubpath | None:
    """
    Chuyển 1 `BezierSubpathOut` sang tọa độ mặt tờ giấy (mm, top-left), chuẩn hóa chiều vòng cắt
    CW thống nhất và dời điểm hạ dao (start/end) về chính giữa đoạn mượt xuôi đúng `target_dir`.
    """
    if not sp.segments:
        return None

    curr = transform_local_point_mm(sp.start[0], sp.start[1], cut_width_mm, cut_height_mm, placement)
    raw_segs: list[CubicSeg] = []
    for seg in sp.segments:
        c1 = transform_local_point_mm(seg.cp1[0], seg.cp1[1], cut_width_mm, cut_height_mm, placement)
        c2 = transform_local_point_mm(seg.cp2[0], seg.cp2[1], cut_width_mm, cut_height_mm, placement)
        p3 = transform_local_point_mm(seg.end[0], seg.end[1], cut_width_mm, cut_height_mm, placement)
        if (
            math.hypot(p3[0] - curr[0], p3[1] - curr[1]) < 1e-5
            and math.hypot(c1[0] - curr[0], c1[1] - curr[1]) < 1e-5
            and math.hypot(c2[0] - p3[0], c2[1] - p3[1]) < 1e-5
        ):
            continue
        raw_segs.append((curr, c1, c2, p3))
        curr = p3

    if not raw_segs:
        return None

    if not sp.closed:
        return NormalizedCutSubpath(start=raw_segs[0][0], segments=raw_segs, closed=False)

    # Bảo đảm vòng kín khép khít hoàn toàn trước khi đảo chiều / xoay vòng điểm bắt đầu
    first_pt = raw_segs[0][0]
    last_p0, last_c1, last_c2, last_p3 = raw_segs[-1]
    close_gap = math.hypot(last_p3[0] - first_pt[0], last_p3[1] - first_pt[1])
    if close_gap > 1e-3:
        raw_segs.append(_make_line_cubic(last_p3, first_pt))
    elif close_gap > 0.0:
        raw_segs[-1] = (last_p0, last_c1, last_c2, first_pt)

    # 1. Thống nhất chiều vòng cắt CW (`signed_area > 0` trong hệ trục top-left)
    segs = _reverse_closed_segments(raw_segs) if _signed_area_top_left(raw_segs) < 0.0 else raw_segs

    # 2. Tìm điểm nội tại mượt nhất trên cung có tiếp tuyến khớp `target_dir`
    dir_norm = math.hypot(target_dir[0], target_dir[1])
    dx_t, dy_t = (target_dir[0] / dir_norm, target_dir[1] / dir_norm) if dir_norm > 1e-9 else (1.0, 0.0)

    best_score = float("-inf")
    best_idx = 0
    best_t = 0.5

    for idx, seg in enumerate(segs):
        seg_len = _segment_arc_length(seg)
        if seg_len < 1e-4:
            continue
        for t in (0.25, 0.5, 0.75):
            tx, ty, speed, kappa = _cubic_derivative_and_curvature(seg, t)
            if speed < 1e-7:
                continue
            align = tx * dx_t + ty * dy_t  # [-1, +1]
            smoothness = 1.0 / (1.0 + 3.0 * kappa)
            clearance = min(min(t, 1.0 - t) * seg_len, 12.0) / 12.0
            center_bonus = 1.0 if abs(t - 0.5) < 1e-6 else 0.92
            score = (align * 10.0) + (smoothness * 1.5) + (clearance * 1.2) + (center_bonus * 0.1)
            if score > best_score:
                best_score = score
                best_idx = idx
                best_t = t

    if best_score == float("-inf"):
        return NormalizedCutSubpath(start=segs[0][0], segments=segs, closed=True)

    # 3. Tách cung tối ưu bằng De Casteljau tại `best_t` và xoay vòng điểm bắt đầu về `mid`
    left_half, right_half = _split_cubic_de_casteljau(segs[best_idx], best_t)
    reordered: list[CubicSeg] = [right_half, *segs[best_idx + 1 :], *segs[:best_idx], left_half]
    return NormalizedCutSubpath(start=right_half[0], segments=reordered, closed=True)
