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


@dataclass(frozen=True)
class _StraightRun:
    start_idx: int
    end_idx: int
    p_start: np.ndarray
    p_end: np.ndarray
    unit_dir: np.ndarray


def _make_linear_segment(p0: np.ndarray, p3: np.ndarray) -> CubicSegment:
    c1 = p0 + (p3 - p0) / 3.0
    c2 = p0 + (p3 - p0) * (2.0 / 3.0)
    return CubicSegment(
        cp1=(round(float(c1[0]), 3), round(float(c1[1]), 3)),
        cp2=(round(float(c2[0]), 3), round(float(c2[1]), 3)),
        end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
    )


def _fit_tls_line(sub_pts: np.ndarray) -> tuple[np.ndarray, np.ndarray, float, np.ndarray]:
    """Khớp đường thẳng tối ưu trực giao (Total Least Squares) qua tập điểm, trả (mean, unit_dir, max_err, signed_perp)."""
    mean = np.mean(sub_pts, axis=0)
    centered = sub_pts - mean
    chord = sub_pts[-1] - sub_pts[0]
    chord_len = float(np.linalg.norm(chord))
    if len(sub_pts) <= 2 or chord_len < 1e-9:
        u = _unit_vec(chord)
    else:
        _, _, vh = np.linalg.svd(centered, full_matrices=False)
        u = vh[0]
        if float(np.dot(u, chord)) < 0.0:
            u = -u
        u = _unit_vec(u)

    normal = np.array([-u[1], u[0]], dtype=np.float64)
    signed = centered @ normal
    max_err = float(np.max(np.abs(signed))) if len(signed) > 0 else 0.0
    return mean, u, max_err, signed


def _is_true_straight_run(sub_pts: np.ndarray, *, min_length_mm: float, line_tol_mm: float) -> bool:
    """Kiểm tra chặt một chuỗi điểm là đoạn thẳng thật (loại trừ cung tròn bán kính lớn bị cong đều về 1 phía)."""
    if len(sub_pts) < 3:
        return False
    chord = sub_pts[-1] - sub_pts[0]
    chord_len = float(np.linalg.norm(chord))
    if chord_len < min_length_mm:
        return False

    _, u, max_err, _ = _fit_tls_line(sub_pts)
    if max_err > line_tol_mm:
        return False

    # Kiểm tra tịnh tiến đơn điệu dọc theo trục đoạn thẳng (không gấp ngược)
    proj = (sub_pts - sub_pts[0]) @ u
    if float(np.min(np.diff(proj))) < -0.15:
        return False

    # Kiểm tra chống nhầm cung tròn/elip bán kính lớn (sagitta đều về 1 phía + góc quay cung > 1.9°)
    chord_u = chord / chord_len
    chord_n = np.array([-chord_u[1], chord_u[0]], dtype=np.float64)
    d_chord = (sub_pts - sub_pts[0]) @ chord_n
    m = len(d_chord)
    mid = d_chord[max(1, m // 4) : min(m - 1, (3 * m) // 4 + 1)]
    if len(mid) >= 3:
        mean_sag = float(np.mean(mid))
        abs_sag = abs(mean_sag)
        same_sign_ratio = float(np.mean(np.sign(mid) == np.sign(mean_sag))) if abs_sag > 1e-9 else 0.0
        est_arc_deg = math.degrees(8.0 * abs_sag / max(chord_len, 1e-6))
        if abs_sag > 0.016 and same_sign_ratio >= 0.80 and est_arc_deg > 1.9:
            return False

    # Kiểm tra góc đổi hướng giữa 1/3 đầu và 1/3 cuối (cung tròn/elip luôn uốn đều, đoạn thẳng thật ~0°)
    if m >= 9:
        k = max(3, m // 3)
        _, u_head, _, _ = _fit_tls_line(sub_pts[:k])
        _, u_tail, _, _ = _fit_tls_line(sub_pts[m - k :])
        turn_cos = float(np.clip(np.dot(u_head, u_tail), -1.0, 1.0))
        if math.degrees(math.acos(turn_cos)) > 2.0:
            return False

    return True


def _extract_straight_runs(
    pts: np.ndarray,
    *,
    min_length_mm: float = 4.0,
    line_tol_mm: float = 0.075,
    step_mm: float = 0.35,
) -> list[_StraightRun]:
    """
    Phát hiện các đoạn thẳng dài thật sự nằm trên chuỗi điểm đều (vd cạnh đứng thân tem, cạnh tem bo góc)
    để khóa thẳng tuyệt đối (`0.00 mm` gợn sóng) trước khi khớp Cubic Bezier cho các cung bo cong.
    """
    n = len(pts)
    min_pts = max(4, int(math.ceil(min_length_mm / max(step_mm, 0.15))))
    if n < min_pts:
        return []

    runs: list[_StraightRun] = []
    i = 0
    axis_snap_cos = math.cos(math.radians(0.65))
    trim_angle_cos = math.cos(math.radians(8.0))

    while i <= n - min_pts:
        init_end = i + min_pts - 1
        _, _, init_err, _ = _fit_tls_line(pts[i : init_end + 1])
        if init_err > line_tol_mm:
            i += 1
            continue

        # Mở rộng tối đa về bên phải bằng exponential + binary search
        lo = init_end
        hi = min(n - 1, init_end + 1)
        step = 1
        while hi < n - 1:
            _, _, err_hi, _ = _fit_tls_line(pts[i : hi + 1])
            if err_hi <= line_tol_mm:
                lo = hi
                step *= 2
                hi = min(n - 1, lo + step)
            else:
                break
        if hi == n - 1:
            _, _, err_last, _ = _fit_tls_line(pts[i : hi + 1])
            if err_last <= line_tol_mm:
                lo = hi

        left, right = lo, hi
        while left + 1 < right:
            mid = (left + right) // 2
            _, _, err_mid, _ = _fit_tls_line(pts[i : mid + 1])
            if err_mid <= line_tol_mm:
                left = mid
            else:
                right = mid
        j = left

        if j - i + 1 < min_pts:
            i += 1
            continue

        # Khớp trục đường thẳng trên lõi giữa (tránh phần đầu/đuôi chớm vào góc bo làm nghiêng trục)
        span = j - i + 1
        pad = min(max(1, span // 8), max(1, int(round(1.5 / max(step_mm, 0.15))))) if span >= min_pts + 4 else 0
        core = pts[i + pad : j - pad + 1] if (j - i + 1 - 2 * pad) >= 4 else pts[i : j + 1]
        mean, u, _, _ = _fit_tls_line(core)

        # Khóa thẳng đứng/ngang tuyệt đối nếu lệch trục < 0.65° và lõi vẫn thỏa sai số chặt
        for axis in (
            np.array([1.0, 0.0], dtype=np.float64),
            np.array([-1.0, 0.0], dtype=np.float64),
            np.array([0.0, 1.0], dtype=np.float64),
            np.array([0.0, -1.0], dtype=np.float64),
        ):
            if float(np.dot(u, axis)) >= axis_snap_cos:
                axis_n = np.array([-axis[1], axis[0]], dtype=np.float64)
                axis_err = float(np.max(np.abs((core - mean) @ axis_n)))
                if axis_err <= line_tol_mm * 0.85:
                    u = axis
                break

        normal = np.array([-u[1], u[0]], dtype=np.float64)
        trim_tol = line_tol_mm * 0.48

        # Thu gọn 2 đầu về đúng tiếp điểm thật (không lấn vào góc bo tròn)
        a, b = i, j
        while a < b - 2:
            if a == 0 and abs(float((pts[a] - mean) @ normal)) <= line_tol_mm * 0.85:
                break
            perp_a = abs(float((pts[a] - mean) @ normal))
            v_loc = pts[min(b, a + 2)] - pts[a]
            v_len = float(np.linalg.norm(v_loc))
            ang_ok = (float(np.dot(v_loc, u)) / v_len) >= trim_angle_cos if v_len > 1e-9 else True
            if perp_a > trim_tol or not ang_ok:
                a += 1
            else:
                break

        while b > a + 2:
            if b == n - 1 and abs(float((pts[b] - mean) @ normal)) <= line_tol_mm * 0.85:
                break
            perp_b = abs(float((pts[b] - mean) @ normal))
            v_loc = pts[b] - pts[max(a, b - 2)]
            v_len = float(np.linalg.norm(v_loc))
            ang_ok = (float(np.dot(v_loc, u)) / v_len) >= trim_angle_cos if v_len > 1e-9 else True
            if perp_b > trim_tol or not ang_ok:
                b -= 1
            else:
                break

        sub = pts[a : b + 1]
        if _is_true_straight_run(sub, min_length_mm=min_length_mm, line_tol_mm=line_tol_mm):
            # Chiếu trực giao 2 đầu lên trục đường thẳng chuẩn (giữ nguyên đầu mút nếu chạm đúng góc nhọn đầu/cuối)
            p_start = pts[a].copy() if a == 0 else mean + u * float((pts[a] - mean) @ u)
            p_end = pts[b].copy() if b == n - 1 else mean + u * float((pts[b] - mean) @ u)
            final_u = _unit_vec(p_end - p_start)
            if float(np.linalg.norm(p_end - p_start)) >= min_length_mm:
                runs.append(_StraightRun(start_idx=a, end_idx=b, p_start=p_start, p_end=p_end, unit_dir=final_u))
                i = max(b, i + 1)
                continue

        i += max(1, (j - i) // 3)

    return runs


def _fit_curve_subchain_with_tangents(
    raw_sub: np.ndarray,
    *,
    p_start: np.ndarray,
    p_end: np.ndarray,
    locked_t1: np.ndarray | None,
    locked_t2: np.ndarray | None,
    max_error_mm: float,
    smooth_cap: float,
) -> list[CubicSegment]:
    """Làm mượt cung cong nằm giữa 2 đoạn thẳng/góc và khớp Cubic Bezier có khóa tiếp tuyến G1."""
    chain = raw_sub.copy()
    chain[0] = p_start
    chain[-1] = p_end

    if len(chain) <= 2:
        if locked_t1 is None and locked_t2 is None:
            return [_make_linear_segment(p_start, p_end)]
        dist = float(np.linalg.norm(p_end - p_start)) / 3.0
        t1 = locked_t1 if locked_t1 is not None else _unit_vec(p_end - p_start)
        t2 = locked_t2 if locked_t2 is not None else _unit_vec(p_start - p_end)
        c1 = p_start + t1 * dist
        c2 = p_end + t2 * dist
        return [
            CubicSegment(
                cp1=(round(float(c1[0]), 3), round(float(c1[1]), 3)),
                cp2=(round(float(c2[0]), 3), round(float(c2[1]), 3)),
                end=(round(float(p_end[0]), 3), round(float(p_end[1]), 3)),
            )
        ]

    smooth_chain = _taubin_smooth_chain(chain, closed=False, max_displacement_mm=smooth_cap)
    smooth_chain[0] = p_start
    smooth_chain[-1] = p_end

    if len(smooth_chain) <= 2:
        return [_make_linear_segment(p_start, p_end)]

    clen = _polyline_perimeter(smooth_chain, closed=False)
    tw = min(1.5, max(0.3, clen * 0.12))
    natural_t1 = _unit_vec(_walk_arc_point(smooth_chain, 0, +1, tw, closed=False) - smooth_chain[0])
    natural_t2 = _unit_vec(_walk_arc_point(smooth_chain, len(smooth_chain) - 1, -1, tw, closed=False) - smooth_chain[-1])

    # Chỉ khóa tiếp tuyến G1 khi hướng đoạn thẳng nối mượt với cung cong (< 38°)
    smooth_join_cos = math.cos(math.radians(38.0))
    t1 = locked_t1 if (locked_t1 is not None and float(np.dot(locked_t1, natural_t1)) >= smooth_join_cos) else natural_t1
    t2 = locked_t2 if (locked_t2 is not None and float(np.dot(locked_t2, natural_t2)) >= smooth_join_cos) else natural_t2

    return _fit_cubic_recursive(smooth_chain, t1, t2, max_error_mm)


def _fit_open_chain_hybrid(
    chain: np.ndarray,
    *,
    max_error_mm: float,
    smooth_cap: float,
    min_line_len_mm: float = 4.0,
) -> list[CubicSegment]:
    """
    Khớp 1 chuỗi mở giữa 2 góc nhọn theo kiến trúc lai Straight-Line + Tangent-Locked Cubic Bezier:
    - Các đoạn thẳng thật (`>= min_line_len_mm`) được khóa thẳng tuyệt đối (không lượn sóng S-curve).
    - Các cung cong nối giữa 2 đoạn thẳng được khóa tiếp tuyến G1 mượt hoàn hảo.
    """
    if len(chain) <= 2:
        return [_make_linear_segment(chain[0], chain[-1])]

    # Nếu toàn bộ chuỗi đã thẳng tắp → trả 1 đoạn thẳng duy nhất
    v = chain[-1] - chain[0]
    v_len = float(np.linalg.norm(v))
    if v_len > 1e-6:
        rel = chain - chain[0]
        dev = np.abs(rel[:, 0] * v[1] - rel[:, 1] * v[0]) / v_len
        if float(np.max(dev)) <= max(0.04, smooth_cap * 0.25):
            return [_make_linear_segment(chain[0], chain[-1])]

    chain_len = _polyline_perimeter(chain, closed=False)
    step_mm = min(0.45, max(0.22, chain_len / 260.0))
    uniform = _resample_polyline(chain, step_mm, closed=False)
    line_tol = min(0.085, max(0.045, max_error_mm * 0.45))

    runs = _extract_straight_runs(
        uniform,
        min_length_mm=min_line_len_mm,
        line_tol_mm=line_tol,
        step_mm=step_mm,
    )

    if not runs:
        return _fit_curve_subchain_with_tangents(
            chain,
            p_start=chain[0],
            p_end=chain[-1],
            locked_t1=None,
            locked_t2=None,
            max_error_mm=max_error_mm,
            smooth_cap=smooth_cap,
        )

    out: list[CubicSegment] = []
    cursor_idx = 0
    cursor_pt = uniform[0]
    prev_dir: np.ndarray | None = None

    for run in runs:
        if run.start_idx > cursor_idx and float(np.linalg.norm(run.p_start - cursor_pt)) > 0.03:
            out.extend(
                _fit_curve_subchain_with_tangents(
                    uniform[cursor_idx : run.start_idx + 1],
                    p_start=cursor_pt,
                    p_end=run.p_start,
                    locked_t1=prev_dir,
                    locked_t2=-run.unit_dir,
                    max_error_mm=max_error_mm,
                    smooth_cap=smooth_cap,
                )
            )
            line_start = run.p_start
        else:
            line_start = cursor_pt

        if float(np.linalg.norm(run.p_end - line_start)) > 0.03:
            out.append(_make_linear_segment(line_start, run.p_end))
            cursor_pt = run.p_end
            prev_dir = run.unit_dir
        cursor_idx = run.end_idx

    last_idx = len(uniform) - 1
    if cursor_idx < last_idx and float(np.linalg.norm(uniform[-1] - cursor_pt)) > 0.03:
        out.extend(
            _fit_curve_subchain_with_tangents(
                uniform[cursor_idx:],
                p_start=cursor_pt,
                p_end=uniform[-1],
                locked_t1=prev_dir,
                locked_t2=None,
                max_error_mm=max_error_mm,
                smooth_cap=smooth_cap,
            )
        )

    return out


def _rotate_closed_to_max_curvature(pts: np.ndarray, window_mm: float = 1.6) -> np.ndarray:
    """Xoay mảng đa giác kín sao cho chỉ số 0 nằm ở điểm uốn cong mạnh nhất (tránh cắt ngang giữa 1 cạnh thẳng)."""
    n = len(pts)
    if n < 6:
        return pts
    min_cos = 2.0
    best_idx = 0
    for i in range(n):
        p_prev = _walk_arc_point(pts, i, -1, window_mm, closed=True)
        p_next = _walk_arc_point(pts, i, +1, window_mm, closed=True)
        v1 = pts[i] - p_prev
        v2 = p_next - pts[i]
        n1, n2 = float(np.linalg.norm(v1)), float(np.linalg.norm(v2))
        if n1 < 1e-9 or n2 < 1e-9:
            continue
        c = float(np.clip(np.dot(v1, v2) / (n1 * n2), -1.0, 1.0))
        if c < min_cos:
            min_cos = c
            best_idx = i
    if best_idx == 0:
        return pts
    return np.vstack([pts[best_idx:], pts[:best_idx]])


def fit_closed_contour_to_bezier(
    contour_mm: np.ndarray,
    *,
    max_error_mm: float = 0.18,
    corner_angle_deg: float = 52.0,
) -> BezierSubpath:
    """Khớp 1 đa giác đóng `mm` thành đường cong Cubic Bezier kín, ít điểm neo & mượt chuẩn máy bế."""
    # Dùng epsilon siêu mảnh (0.012 mm) để giữ nguyên độ cong liên tục của cung tròn lớn,
    # tránh làm phẳng cung tròn thành nhiều dây cung trước khi nhận diện đoạn thẳng thật.
    pts = simplify_closed_polygon(contour_mm, epsilon=min(0.015, max(0.008, max_error_mm * 0.08)))
    n = len(pts)
    if n < 3:
        p0 = (round(float(pts[0][0]), 3), round(float(pts[0][1]), 3)) if n > 0 else (0.0, 0.0)
        return BezierSubpath(start=p0, segments=[], closed=True)

    corners = _detect_corner_indices(pts, corner_angle_deg=corner_angle_deg)
    segments: list[CubicSegment] = []
    smooth_cap = max(0.08, min(0.28, max_error_mm * 1.15))
    perim_total = _polyline_perimeter(pts, closed=True)
    min_line_len = max(5.0, min(7.0, perim_total * 0.022))

    if len(corners) >= 2:
        # Tách đa giác thành từng cung giữa 2 góc nhọn thật liên tiếp, khóa cứng các đoạn thẳng dài
        start_pt = pts[corners[0]]
        for idx in range(len(corners)):
            c_start = corners[idx]
            c_end = corners[(idx + 1) % len(corners)]
            if c_end > c_start:
                chain = pts[c_start : c_end + 1]
            else:
                chain = np.vstack([pts[c_start:], pts[: c_end + 1]])

            segments.extend(
                _fit_open_chain_hybrid(
                    chain,
                    max_error_mm=max_error_mm,
                    smooth_cap=smooth_cap,
                    min_line_len_mm=min_line_len,
                )
            )

        return BezierSubpath(
            start=(round(float(start_pt[0]), 3), round(float(start_pt[1]), 3)),
            segments=segments,
            closed=True,
        )

    # Đường cong kín không có góc nhọn: kiểm tra xem có các cạnh thẳng dài thực sự không (vd chữ nhật bo góc, viên thuốc)
    step_mm = min(0.45, max(0.22, perim_total / 260.0))
    uniform_closed = _resample_polyline(pts, step_mm, closed=True)
    rotated = _rotate_closed_to_max_curvature(uniform_closed)
    open_ring = np.vstack([rotated, rotated[0]])
    line_tol = min(0.085, max(0.045, max_error_mm * 0.45))
    closed_min_line_len = max(7.0, min(11.0, perim_total * 0.04))
    closed_runs = _extract_straight_runs(
        open_ring,
        min_length_mm=closed_min_line_len,
        line_tol_mm=line_tol,
        step_mm=step_mm,
    )
    total_straight_len = sum(float(np.linalg.norm(r.p_end - r.p_start)) for r in closed_runs)

    # Chỉ áp dụng lai Line+Bezier trên vòng kín không góc khi tổng chiều dài cạnh thẳng chiếm >= 20% chu vi
    # (tránh nhận nhầm vùng phẳng ngắn ở đỉnh hình elip dẹt thành đoạn thẳng).
    if closed_runs and total_straight_len >= perim_total * 0.20:
        # Khớp kín bắt đầu đúng tại đầu đoạn thẳng đầu tiên để đảm bảo G1 mượt xuyên qua điểm nối vòng kín
        first_run = closed_runs[0]
        ring_n = len(rotated)
        out_closed: list[CubicSegment] = []
        num_runs = len(closed_runs)

        for r_idx in range(num_runs):
            curr_run = closed_runs[r_idx]
            next_run = closed_runs[(r_idx + 1) % num_runs]

            out_closed.append(_make_linear_segment(curr_run.p_start, curr_run.p_end))

            a_idx = curr_run.end_idx % ring_n
            b_idx = next_run.start_idx % ring_n
            if b_idx > a_idx:
                arc_pts = rotated[a_idx : b_idx + 1]
            elif b_idx < a_idx:
                arc_pts = np.vstack([rotated[a_idx:], rotated[: b_idx + 1]])
            else:
                arc_pts = np.vstack([curr_run.p_end, next_run.p_start])

            if len(arc_pts) >= 2 and float(np.linalg.norm(next_run.p_start - curr_run.p_end)) > 0.03:
                out_closed.extend(
                    _fit_curve_subchain_with_tangents(
                        arc_pts,
                        p_start=curr_run.p_end,
                        p_end=next_run.p_start,
                        locked_t1=curr_run.unit_dir,
                        locked_t2=-next_run.unit_dir,
                        max_error_mm=max_error_mm,
                        smooth_cap=smooth_cap,
                    )
                )

        if out_closed:
            return BezierSubpath(
                start=(round(float(first_run.p_start[0]), 3), round(float(first_run.p_start[1]), 3)),
                segments=out_closed,
                closed=True,
            )

    # Đường cong kín hoàn toàn mượt không có đoạn thẳng (vd hình tròn, oval, hình hữu cơ uốn lượn)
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
