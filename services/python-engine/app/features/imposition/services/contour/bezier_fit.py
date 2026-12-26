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


def _detect_corner_indices(points: np.ndarray, corner_angle_deg: float = 52.0) -> list[int]:
    n = len(points)
    if n < 3:
        return [0]

    cos_thresh = math.cos(math.radians(corner_angle_deg))
    corners: list[int] = []
    for i in range(n):
        prev_pt = points[(i - 1) % n]
        curr_pt = points[i]
        next_pt = points[(i + 1) % n]

        v1 = curr_pt - prev_pt
        v2 = next_pt - curr_pt
        n1 = float(np.linalg.norm(v1))
        n2 = float(np.linalg.norm(v2))
        if n1 < 1e-9 or n2 < 1e-9:
            continue

        cos_angle = float(np.clip(np.dot(v1, v2) / (n1 * n2), -1.0, 1.0))
        # Góc đổi hướng >= corner_angle_deg tương ứng cos <= cos(corner_angle_deg)
        if cos_angle <= cos_thresh:
            corners.append(i)

    return corners


def _unit_vec(v: np.ndarray) -> np.ndarray:
    norm = float(np.linalg.norm(v))
    if norm < 1e-9:
        return np.array([1.0, 0.0], dtype=np.float64)
    return v / norm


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
    n = len(pts)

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

    if max_err <= max_error or depth >= 8 or max_idx <= 0 or max_idx >= n - 1:
        return [
            CubicSegment(
                cp1=(round(float(p1[0]), 3), round(float(p1[1]), 3)),
                cp2=(round(float(p2[0]), 3), round(float(p2[1]), 3)),
                end=(round(float(p3[0]), 3), round(float(p3[1]), 3)),
            )
        ]

    # Chia đôi tại điểm sai số lớn nhất với tiếp tuyến mượt chung
    t_center = _unit_vec(pts[max_idx - 1] - pts[max_idx + 1])
    left_segs = _fit_cubic_recursive(pts[: max_idx + 1], t_hat1, t_center, max_error, depth + 1)
    right_segs = _fit_cubic_recursive(pts[max_idx:], -t_center, t_hat2, max_error, depth + 1)
    return left_segs + right_segs


def fit_closed_contour_to_bezier(
    contour_mm: np.ndarray,
    *,
    max_error_mm: float = 0.18,
    corner_angle_deg: float = 52.0,
) -> BezierSubpath:
    """Khớp 1 đa giác đóng `mm` thành đường cong Cubic Bezier kín, ít điểm neo & mượt."""
    pts = simplify_closed_polygon(contour_mm, epsilon=max(0.04, max_error_mm * 0.35))
    n = len(pts)
    if n < 3:
        p0 = (round(float(pts[0][0]), 3), round(float(pts[0][1]), 3)) if n > 0 else (0.0, 0.0)
        return BezierSubpath(start=p0, segments=[], closed=True)

    corners = _detect_corner_indices(pts, corner_angle_deg=corner_angle_deg)
    segments: list[CubicSegment] = []

    if len(corners) >= 2:
        # Tách đa giác thành từng cung giữa 2 góc nhọn liên tiếp
        start_pt = pts[corners[0]]
        for idx in range(len(corners)):
            c_start = corners[idx]
            c_end = corners[(idx + 1) % len(corners)]
            if c_end > c_start:
                chain = pts[c_start : c_end + 1]
            else:
                chain = np.vstack([pts[c_start:], pts[: c_end + 1]])

            if len(chain) == 2:
                # Đoạn thẳng giữa 2 góc nhọn (vd cạnh tem vuông/chữ nhật)
                p0, p3 = chain[0], chain[1]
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
                t1 = _unit_vec(chain[1] - chain[0])
                t2 = _unit_vec(chain[-2] - chain[-1])
                segments.extend(_fit_cubic_recursive(chain, t1, t2, max_error_mm))

        return BezierSubpath(
            start=(round(float(start_pt[0]), 3), round(float(start_pt[1]), 3)),
            segments=segments,
            closed=True,
        )

    # Đường cong kín hoàn toàn mượt (không góc nhọn — vd hình tròn, oval, hình bo tròn)
    # Chia thành 4 cung (hoặc 2 cung nếu rất ít điểm) với tiếp tuyến liên tục tại các điểm nối
    split_count = 4 if n >= 8 else 2
    step = n / float(split_count)
    indices = [int(round(k * step)) % n for k in range(split_count)]
    # Bảo đảm không trùng index
    indices = sorted(set(indices))
    if len(indices) < 2:
        indices = [0, n // 2]

    start_pt = pts[indices[0]]
    for idx in range(len(indices)):
        i0 = indices[idx]
        i1 = indices[(idx + 1) % len(indices)]
        if i1 > i0:
            chain = pts[i0 : i1 + 1]
        else:
            chain = np.vstack([pts[i0:], pts[: i1 + 1]])

        # Tiếp tuyến trung tâm tại i0 (đi tới) và i1 (đi ngược lại) để bảo đảm G1 smooth qua khớp nối
        t1 = _unit_vec(pts[(i0 + 1) % n] - pts[(i0 - 1) % n])
        t2 = _unit_vec(pts[(i1 - 1) % n] - pts[(i1 + 1) % n])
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
