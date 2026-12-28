"""
Khớp đường cong Cubic Bezier thuần Python (`numpy`) — KHÔNG cần `potrace` (`bezier_fit.py`).

Quy trình chuẩn Graphics Gems (Philip Schneider) + Ramer-Douglas-Peucker:
1. Làm sạch & tối giản đa giác kín bằng RDP ở sai số siêu nhỏ (`0.08 mm`) để bỏ răng cưa pixel.
2. Tách chuỗi điểm tại các góc nhọn (góc đổi hướng `>= 52°`) để giữ góc sắc nét cho tem vuông/chữ nhật/đa giác.
3. Trên từng cung cong trơn, khớp đường cong Cubic Bezier bằng chord-length parameterization +
   least-squares solver cho `(alpha1, alpha2)` và chia đôi đệ quy tại điểm sai số lớn nhất nếu vượt `max_error_mm`.
4. Xuất đồng thời danh sách segment Bezier (`start`, `cp1`, `cp2`, `end`) cho PDF/PLT và chuỗi SVG `d="M ... C ... Z"`.
"""

from __future__ import annotations

import math
from dataclasses import dataclass

import numpy as np


@dataclass(frozen=True)
class CubicSegment:
    cp1: tuple[float, float]
    cp2: tuple[float, float]
    end: tuple[float, float]


@dataclass(frozen=True)
class BezierSubpath:
    start: tuple[float, float]
    segments: list[CubicSegment]
    closed: bool = True


def _rdp_open(points: np.ndarray, epsilon: float) -> np.ndarray:
    if len(points) <= 2:
        return points

    start = points[0]
    end = points[-1]
    line_vec = end - start
    line_len = float(np.linalg.norm(line_vec))

    if line_len < 1e-9:
        dists = np.linalg.norm(points - start, axis=1)
    else:
        # Khoảng cách vuông góc từ từng điểm tới đoạn [start, end]
        rel = points - start
        cross = np.abs(rel[:, 0] * line_vec[1] - rel[:, 1] * line_vec[0])
        dists = cross / line_len

    max_idx = int(np.argmax(dists))
    max_dist = float(dists[max_idx])

    if max_dist > epsilon and 0 < max_idx < len(points) - 1:
        left = _rdp_open(points[: max_idx + 1], epsilon)
        right = _rdp_open(points[max_idx:], epsilon)
        return np.vstack([left[:-1], right])

    return np.vstack([start, end])


def simplify_closed_polygon(points: np.ndarray, epsilon: float = 0.08) -> np.ndarray:
    """Giảm điểm răng cưa pixel của đa giác kín mà vẫn giữ biên dạng chính xác trong `epsilon` mm."""
    if len(points) <= 4:
        return points.copy()

    # Loại bỏ các điểm trùng liên tiếp
    diffs = np.linalg.norm(np.diff(points, axis=0), axis=1)
    keep = np.concatenate([[True], diffs > 1e-6])
    pts = points[keep]
    if len(pts) > 2 and np.linalg.norm(pts[0] - pts[-1]) < 1e-6:
        pts = pts[:-1]
    if len(pts) <= 4:
        return pts

    # Chọn điểm xa nhất so với điểm 0 để tách 2 nửa mở rồi chạy RDP
    dists = np.linalg.norm(pts - pts[0], axis=1)
    far_idx = int(np.argmax(dists))
    if far_idx == 0 or far_idx == len(pts) - 1:
        return pts

    half1 = _rdp_open(pts[: far_idx + 1], epsilon)
    half2 = _rdp_open(np.vstack([pts[far_idx:], pts[0]]), epsilon)
    combined = np.vstack([half1[:-1], half2[:-1]])
    return combined if len(combined) >= 3 else pts


def _polyline_perimeter(points: np.ndarray, closed: bool = True) -> float:
    if len(points) < 2:
        return 0.0
    diffs = np.linalg.norm(np.diff(points, axis=0), axis=1)
    total = float(np.sum(diffs))
    if closed and len(points) >= 3:
        total += float(np.linalg.norm(points[0] - points[-1]))
    return total


def _walk_arc_point(
    points: np.ndarray,
    start_idx: int,
    step_dir: int,
    target_dist: float,
    *,
    closed: bool,
) -> np.ndarray:
    """Đi dọc theo đường gấp khúc từ `start_idx` theo hướng `step_dir` (`+1`/`-1`) đúng độ dài cung `target_dist`."""
    n = len(points)
    curr_idx = start_idx
    curr_pt = points[curr_idx]
    rem = max(target_dist, 1e-6)
    steps = 0
    max_steps = n if closed else (n - 1)

    while steps < max_steps:
        next_idx = (curr_idx + step_dir) % n if closed else (curr_idx + step_dir)
        if not closed and (next_idx < 0 or next_idx >= n):
            return curr_pt
        next_pt = points[next_idx]
        seg_len = float(np.linalg.norm(next_pt - curr_pt))
        if seg_len >= rem and seg_len > 1e-9:
            return curr_pt + (next_pt - curr_pt) * (rem / seg_len)
        rem -= seg_len
        curr_idx = next_idx
        curr_pt = next_pt
        steps += 1

    return curr_pt


def _detect_corner_indices(points: np.ndarray, corner_angle_deg: float = 52.0) -> list[int]:
    """
    Nhận diện góc nhọn thật theo cửa sổ chiều dài cung đa tỷ lệ (`window_mm`) kèm khử trùng cục bộ (NMS):
    - Tránh bắt nhầm các nấc răng cưa pixel 0.1–0.4 mm trên cung tròn thành góc nhọn.
    - Giữ nguyên 100% góc vuông/góc cổ nối thật ở tem chữ nhật, ngôi sao, tem đầu tròn–thân thẳng.
    """
    n = len(points)
    if n < 3:
        return [0]

    perimeter = _polyline_perimeter(points, closed=True)
    # Với hình ít đỉnh (vd chữ nhật 4 đỉnh, tam giác 3 đỉnh), đo trực tiếp đỉnh liền kề
    if n <= 6:
        window_mm = 0.0
    else:
        window_mm = min(1.8, max(0.35, perimeter * 0.035))

    cos_thresh = math.cos(math.radians(corner_angle_deg))
    # Đo thêm cả góc cục bộ hẹp hơn (`0.45 * window_mm`) để chắc chắn đỉnh thật sự là điểm gãy
    raw_candidates: list[tuple[int, float]] = []
    for i in range(n):
        curr_pt = points[i]
        if window_mm <= 1e-6:
            prev_pt = points[(i - 1) % n]
            next_pt = points[(i + 1) % n]
        else:
            prev_pt = _walk_arc_point(points, i, -1, window_mm, closed=True)
            next_pt = _walk_arc_point(points, i, +1, window_mm, closed=True)

        v1 = curr_pt - prev_pt
        v2 = next_pt - curr_pt
        n1 = float(np.linalg.norm(v1))
        n2 = float(np.linalg.norm(v2))
        if n1 < 1e-9 or n2 < 1e-9:
            continue

        cos_angle = float(np.clip(np.dot(v1, v2) / (n1 * n2), -1.0, 1.0))
        if cos_angle <= cos_thresh:
            # Kiểm tra thêm góc giữa 2 cạnh kề trực tiếp để không chọn điểm giữa đoạn thẳng gần góc
            dv1 = curr_pt - points[(i - 1) % n]
            dv2 = points[(i + 1) % n] - curr_pt
            dn1, dn2 = float(np.linalg.norm(dv1)), float(np.linalg.norm(dv2))
            local_cos = float(np.clip(np.dot(dv1, dv2) / (dn1 * dn2), -1.0, 1.0)) if (dn1 > 1e-9 and dn2 > 1e-9) else cos_angle
            # Ưu tiên đỉnh có góc gãy sắc nhất (cos nhỏ nhất)
            score_cos = 0.65 * cos_angle + 0.35 * local_cos
            raw_candidates.append((i, score_cos))

    if len(raw_candidates) <= 1 or window_mm <= 1e-6:
        return [idx for idx, _ in raw_candidates]

    # Khử trùng cục bộ (NMS): trong phạm vi `window_mm`, chỉ giữ đúng 1 đỉnh góc sắc nhất
    cum = np.zeros(n + 1, dtype=np.float64)
    for i in range(n):
        cum[i + 1] = cum[i] + float(np.linalg.norm(points[(i + 1) % n] - points[i]))

    def _arc_dist(i: int, j: int) -> float:
        d = abs(float(cum[i] - cum[j]))
        return min(d, perimeter - d)

    nms_radius = max(window_mm * 1.15, 0.5)
    sorted_cands = sorted(raw_candidates, key=lambda item: item[1])
    selected: list[int] = []
    for idx, _score in sorted_cands:
        if all(_arc_dist(idx, kept) >= nms_radius for kept in selected):
            selected.append(idx)

    selected.sort()
    return selected


def _resample_polyline(points: np.ndarray, step_mm: float, *, closed: bool) -> np.ndarray:
    """Lấy mẫu đều lại chuỗi điểm theo bước cung `step_mm` để bộ lọc Taubin không bị méo theo mật độ đỉnh."""
    n = len(points)
    if n < 3:
        return points.copy()

    seq = np.vstack([points, points[0]]) if closed else points
    seg_lens = np.linalg.norm(np.diff(seq, axis=0), axis=1)
    total = float(np.sum(seg_lens))
    if total <= step_mm * 1.5:
        return points.copy()

    num_samples = max(4, min(600, int(round(total / max(step_mm, 0.15)))))
    cum = np.concatenate([[0.0], np.cumsum(seg_lens)])
    targets = np.linspace(0.0, total, num_samples, endpoint=not closed)

    out = np.empty((len(targets), 2), dtype=np.float64)
    seg_idx = 0
    num_segs = len(seg_lens)
    for k, s in enumerate(targets):
        while seg_idx < num_segs - 1 and cum[seg_idx + 1] < s:
            seg_idx += 1
        slen = float(seg_lens[seg_idx])
        t = (s - float(cum[seg_idx])) / slen if slen > 1e-9 else 0.0
        t = max(0.0, min(1.0, t))
        out[k] = seq[seg_idx] + (seq[seg_idx + 1] - seq[seg_idx]) * t

    if not closed:
        out[0] = points[0]
        out[-1] = points[-1]
    return out


def _taubin_smooth_chain(
    points: np.ndarray,
    *,
    closed: bool,
    max_displacement_mm: float,
    iterations: int = 4,
    lam: float = 0.50,
    mu: float = -0.52,
) -> np.ndarray:
    """
    Làm mượt nhiễu răng cưa pixel bằng bộ lọc Taubin (không làm co bán kính hình tròn),
    khóa cứng 2 đầu góc với cung mở và kẹp biên độ dịch chuyển để không làm lệch biên dạng thật.
    """
    n = len(points)
    if n <= 3:
        return points.copy()

    if not closed:
        # Nếu đoạn đã gần như thẳng tắp → giữ nguyên 1 đoạn thẳng tuyệt đối (không làm cong cạnh thẳng)
        v = points[-1] - points[0]
        v_len = float(np.linalg.norm(v))
        if v_len > 1e-6:
            rel = points - points[0]
            dev = np.abs(rel[:, 0] * v[1] - rel[:, 1] * v[0]) / v_len
            if float(np.max(dev)) <= max(0.04, max_displacement_mm * 0.25):
                return np.vstack([points[0], points[-1]])

    perim = _polyline_perimeter(points, closed=closed)
    step_mm = min(0.55, max(0.2, perim / 140.0))
    orig = _resample_polyline(points, step_mm, closed=closed)
    if len(orig) <= 3:
        return orig

    pts = orig.copy()
    for _ in range(iterations):
        for weight in (lam, mu):
            if closed:
                avg = 0.5 * (np.roll(pts, 1, axis=0) + np.roll(pts, -1, axis=0))
                pts = pts + weight * (avg - pts)
            else:
                avg = 0.5 * (pts[:-2] + pts[2:])
                pts[1:-1] = pts[1:-1] + weight * (avg - pts[1:-1])

    # Kẹp biên độ dịch chuyển của mỗi điểm để giữ chặt sai số Hausdorff
    if max_displacement_mm > 1e-6:
        delta = pts - orig
        dists = np.linalg.norm(delta, axis=1)
        over = dists > max_displacement_mm
        if np.any(over):
            pts[over] = orig[over] + delta[over] * (max_displacement_mm / dists[over])[:, None]

    if not closed:
        pts[0] = points[0]
        pts[-1] = points[-1]
    return pts


def _unit_vec(v: np.ndarray) -> np.ndarray:
    norm = float(np.linalg.norm(v))
    if norm < 1e-9:
        return np.array([1.0, 0.0], dtype=np.float64)
    return v / norm


def _reparameterize_newton(
    pts: np.ndarray,
    u: np.ndarray,
    p0: np.ndarray,
    p1: np.ndarray,
    p2: np.ndarray,
    p3: np.ndarray,
) -> np.ndarray:
    """1 bước Newton-Raphson chuẩn Philip Schneider hiệu chỉnh tham số `u` giúp 1 cung Cubic ôm sát hơn."""
    t = u[:, None]
    mt = 1.0 - t
    q = (mt**3) * p0 + 3.0 * (mt**2) * t * p1 + 3.0 * mt * (t**2) * p2 + (t**3) * p3
    q1 = 3.0 * (mt**2) * (p1 - p0) + 6.0 * mt * t * (p2 - p1) + 3.0 * (t**2) * (p3 - p2)
    q2 = 6.0 * mt * (p2 - 2.0 * p1 + p0) + 6.0 * t * (p3 - 2.0 * p2 + p1)

    diff = q - pts
    num = np.sum(diff * q1, axis=1)
    den = np.sum(q1 * q1, axis=1) + np.sum(diff * q2, axis=1)
    safe = np.abs(den) > 1e-9
    u_new = u.copy()
    u_new[safe] = np.clip(u[safe] - num[safe] / den[safe], 0.0, 1.0)
    u_new[0] = 0.0
    u_new[-1] = 1.0
    # Bảo đảm đơn điệu tăng
    return np.maximum.accumulate(u_new)


def _chord_length_parameterize(pts: np.ndarray) -> np.ndarray:
    diffs = np.linalg.norm(np.diff(pts, axis=0), axis=1)
    u = np.concatenate([[0.0], np.cumsum(diffs)])
    total = float(u[-1])
    if total < 1e-9:
        return np.linspace(0.0, 1.0, len(pts))
    return u / total


def _eval_cubic(p0: np.ndarray, p1: np.ndarray, p2: np.ndarray, p3: np.ndarray, u: np.ndarray) -> np.ndarray:
    t = u[:, None]
    mt = 1.0 - t
    return (
        (mt**3) * p0
        + 3.0 * (mt**2) * t * p1
        + 3.0 * mt * (t**2) * p2
        + (t**3) * p3
    )


def _generate_bezier(
    pts: np.ndarray,
    u: np.ndarray,
    t_hat1: np.ndarray,
    t_hat2: np.ndarray,
) -> tuple[np.ndarray, np.ndarray, np.ndarray, np.ndarray]:
    p0 = pts[0]
    p3 = pts[-1]

    mt = 1.0 - u
    b0 = mt**3
    b1 = 3.0 * (mt**2) * u
    b2 = 3.0 * mt * (u**2)
    b3 = u**3

    a1 = b1[:, None] * t_hat1[None, :]
    a2 = b2[:, None] * t_hat2[None, :]

    c00 = float(np.sum(a1 * a1))
    c01 = float(np.sum(a1 * a2))
    c11 = float(np.sum(a2 * a2))

    rhs = pts - (b0[:, None] * p0 + b1[:, None] * p0 + b2[:, None] * p3 + b3[:, None] * p3)
    x0 = float(np.sum(a1 * rhs))
    x1 = float(np.sum(a2 * rhs))

    det = c00 * c11 - c01 * c01
    seg_len = float(np.linalg.norm(p3 - p0))
    eps = 1e-6 * seg_len

    if abs(det) > 1e-12:
        alpha_l = (x0 * c11 - x1 * c01) / det
        alpha_r = (c00 * x1 - c01 * x0) / det
    else:
        alpha_l = seg_len / 3.0
        alpha_r = seg_len / 3.0

    # Nếu nghiệm âm hoặc suy biến → dùng khoảng cách heuristic chuẩn Schneider (seg_len / 3)
    if alpha_l < eps or alpha_r < eps or alpha_l > seg_len * 2.0 or alpha_r > seg_len * 2.0:
        dist = seg_len / 3.0
        return p0, p0 + t_hat1 * dist, p3 + t_hat2 * dist, p3

    return p0, p0 + t_hat1 * alpha_l, p3 + t_hat2 * alpha_r, p3


def _fit_cubic_recursive(
    pts: np.ndarray,
    t_hat1: np.ndarray,
    t_hat2: np.ndarray,
    max_error: float,
    depth: int = 0,
) -> list[CubicSegment]:
    n = len(pts)
    if n <= 2:
        p0, p3 = pts[0], pts[-1]
        dist = float(np.linalg.norm(p3 - p0)) / 3.0
        c1 = p0 + t_hat1 * dist
        c2 = p3 + t_hat2 * dist
        return [
            CubicSegment(
                cp1=(round(float(c1[0]), 3), round(float(c1[1]), 3)),
                cp2=(round(float(c2[0]), 3), round(float(c2[1]), 3)),
                end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
            )
        ]

    u = _chord_length_parameterize(pts)
    p0, p1, p2, p3 = _generate_bezier(pts, u, t_hat1, t_hat2)
    fitted = _eval_cubic(p0, p1, p2, p3, u)
    errors = np.linalg.norm(pts - fitted, axis=1)
    max_idx = int(np.argmax(errors))
    max_err = float(errors[max_idx])

    # Tối ưu tham số Newton-Raphson (Philip Schneider) để giảm tối đa số điểm neo trên cung tròn/cong mượt
    if max_error < max_err < max_error * 4.5 and n >= 4:
        for _ in range(3):
            u = _reparameterize_newton(pts, u, p0, p1, p2, p3)
            p0, p1, p2, p3 = _generate_bezier(pts, u, t_hat1, t_hat2)
            fitted = _eval_cubic(p0, p1, p2, p3, u)
            errors = np.linalg.norm(pts - fitted, axis=1)
            max_idx = int(np.argmax(errors))
            max_err = float(errors[max_idx])
            if max_err <= max_error:
                break

    if max_err <= max_error or depth >= 8 or max_idx <= 0 or max_idx >= n - 1:
        return [
            CubicSegment(
                cp1=(round(float(p1[0]), 3), round(float(p1[1]), 3)),
                cp2=(round(float(p2[0]), 3), round(float(p2[1]), 3)),
                end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
            )
        ]

    # Tiếp tuyến mượt đa điểm tại điểm chia đôi (tránh nhiễu góc 45°/90° giữa 2 điểm kế bên)
    chain_len = _polyline_perimeter(pts, closed=False)
    tan_win = min(1.4, max(0.3, chain_len * 0.08))
    prev_pt = _walk_arc_point(pts, max_idx, -1, tan_win, closed=False)
    next_pt = _walk_arc_point(pts, max_idx, +1, tan_win, closed=False)
    t_center = _unit_vec(prev_pt - next_pt)
    left_segs = _fit_cubic_recursive(pts[: max_idx + 1], t_hat1, t_center, max_error, depth + 1)
    right_segs = _fit_cubic_recursive(pts[max_idx:], -t_center, t_hat2, max_error, depth + 1)
    return left_segs + right_segs


def fit_closed_contour_to_bezier(
    contour_mm: np.ndarray,
    *,
    max_error_mm: float = 0.18,
    corner_angle_deg: float = 52.0,
) -> BezierSubpath:
    """Khớp 1 đa giác đóng `mm` thành đường cong Cubic Bezier kín, ít điểm neo & mượt chuẩn máy bế."""
    pts = simplify_closed_polygon(contour_mm, epsilon=max(0.03, max_error_mm * 0.25))
    n = len(pts)
    if n < 3:
        p0 = (round(float(pts[0][0]), 3), round(float(pts[0][1]), 3)) if n > 0 else (0.0, 0.0)
        return BezierSubpath(start=p0, segments=[], closed=True)

    corners = _detect_corner_indices(pts, corner_angle_deg=corner_angle_deg)
    segments: list[CubicSegment] = []
    smooth_cap = max(0.08, min(0.28, max_error_mm * 1.15))

    if len(corners) >= 2:
        # Tách đa giác thành từng cung giữa 2 góc nhọn thật liên tiếp
        start_pt = pts[corners[0]]
        for idx in range(len(corners)):
            c_start = corners[idx]
            c_end = corners[(idx + 1) % len(corners)]
            if c_end > c_start:
                chain = pts[c_start : c_end + 1]
            else:
                chain = np.vstack([pts[c_start:], pts[: c_end + 1]])

            if len(chain) <= 2:
                p0, p3 = chain[0], chain[-1]
                c1 = p0 + (p3 - p0) / 3.0
                c2 = p0 + (p3 - p0) * (2.0 / 3.0)
                segments.append(
                    CubicSegment(
                        cp1=(round(float(c1[0]), 3), round(float(c1[1]), 3)),
                        cp2=(round(float(c2[0]), 3), round(float(c2[1]), 3)),
                        end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
                    )
                )
            else:
                smooth_chain = _taubin_smooth_chain(
                    chain,
                    closed=False,
                    max_displacement_mm=smooth_cap,
                )
                if len(smooth_chain) <= 2:
                    p0, p3 = smooth_chain[0], smooth_chain[-1]
                    c1 = p0 + (p3 - p0) / 3.0
                    c2 = p0 + (p3 - p0) * (2.0 / 3.0)
                    segments.append(
                        CubicSegment(
                            cp1=(round(float(c1[0]), 3), round(float(c1[1]), 3)),
                            cp2=(round(float(c2[0]), 3), round(float(c2[1]), 3)),
                            end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
                        )
                    )
                else:
                    clen = _polyline_perimeter(smooth_chain, closed=False)
                    tw = min(1.5, max(0.3, clen * 0.12))
                    t1 = _unit_vec(_walk_arc_point(smooth_chain, 0, +1, tw, closed=False) - smooth_chain[0])
                    t2 = _unit_vec(_walk_arc_point(smooth_chain, len(smooth_chain) - 1, -1, tw, closed=False) - smooth_chain[-1])
                    segments.extend(_fit_cubic_recursive(smooth_chain, t1, t2, max_error_mm))

        return BezierSubpath(
            start=(round(float(start_pt[0]), 3), round(float(start_pt[1]), 3)),
            segments=segments,
            closed=True,
        )

    # Đường cong kín hoàn toàn mượt (không góc nhọn — vd hình tròn, oval, hình bo tròn)
    smooth_pts = _taubin_smooth_chain(pts, closed=True, max_displacement_mm=smooth_cap)
    m = len(smooth_pts)
    split_count = 4 if m >= 8 else 2
    step = m / float(split_count)
    indices = sorted(set(int(round(k * step)) % m for k in range(split_count)))
    if len(indices) < 2:
        indices = [0, m // 2]

    perim = _polyline_perimeter(smooth_pts, closed=True)
    tw = min(1.5, max(0.3, perim * 0.04))
    start_pt = smooth_pts[indices[0]]
    for idx in range(len(indices)):
        i0 = indices[idx]
        i1 = indices[(idx + 1) % len(indices)]
        if i1 > i0:
            chain = smooth_pts[i0 : i1 + 1]
        else:
            chain = np.vstack([smooth_pts[i0:], smooth_pts[: i1 + 1]])

        # Tiếp tuyến đa điểm tại i0 (đi tới) và i1 (đi ngược lại) bảo đảm G1 smooth qua khớp nối
        t1 = _unit_vec(
            _walk_arc_point(smooth_pts, i0, +1, tw, closed=True)
            - _walk_arc_point(smooth_pts, i0, -1, tw, closed=True)
        )
        t2 = _unit_vec(
            _walk_arc_point(smooth_pts, i1, -1, tw, closed=True)
            - _walk_arc_point(smooth_pts, i1, +1, tw, closed=True)
        )
        segments.extend(_fit_cubic_recursive(chain, t1, t2, max_error_mm))

    return BezierSubpath(
        start=(round(float(start_pt[0]), 3), round(float(start_pt[1]), 3)),
        segments=segments,
        closed=True,
    )


def bezier_subpaths_to_svg_d(subpaths: list[BezierSubpath]) -> str:
    """Chuyển danh sách `BezierSubpath` sang thuộc tính `d` chuẩn SVG (`M ... C ... Z`)."""
    chunks: list[str] = []
    for sp in subpaths:
        if not sp.segments:
            continue
        parts = [f"M {sp.start[0]:.3f} {sp.start[1]:.3f}"]
        for seg in sp.segments:
            parts.append(
                f"C {seg.cp1[0]:.3f} {seg.cp1[1]:.3f} "
                f"{seg.cp2[0]:.3f} {seg.cp2[1]:.3f} "
                f"{seg.end[0]:.3f} {seg.end[1]:.3f}"
            )
        if sp.closed:
            parts.append("Z")
        chunks.append(" ".join(parts))

    return " ".join(chunks)
