"""
Dựng đường bế hình học chuẩn (`circle`, `rectangle`, `ellipse`) bằng Cubic Bezier
chính xác toán học (4 đoạn neo, không răng cưa pixel) kèm đa giác tham chiếu cho Preflight.
"""

from __future__ import annotations

import math

import numpy as np

from app.features.imposition.services.contour.bezier_fit import BezierSubpath, CubicSegment

# Hằng số Cubic Bezier chuẩn xấp xỉ cung tròn 90°: (4/3) * tan(pi/8)
KAPPA = 0.5522847498


def _line_segment(a: tuple[float, float], b: tuple[float, float]) -> CubicSegment:
    c1 = (round(a[0] + (b[0] - a[0]) / 3.0, 3), round(a[1] + (b[1] - a[1]) / 3.0, 3))
    c2 = (round(a[0] + (b[0] - a[0]) * (2.0 / 3.0), 3), round(a[1] + (b[1] - a[1]) * (2.0 / 3.0), 3))
    return CubicSegment(cp1=c1, cp2=c2, end=(round(b[0], 3), round(b[1], 3)))


def build_geometric_cut_subpath(
    shape: str,
    width_mm: float,
    height_mm: float,
) -> tuple[BezierSubpath, np.ndarray]:
    """
    Trả về `(BezierSubpath, reference_polygon_mm)` trong hệ tọa độ cục bộ `[0..w, 0..h]`:
    - `rectangle`: hình chữ nhật 4 cạnh thẳng chính xác tuyệt đối.
    - `circle` / `ellipse`: 4 cung Cubic Bezier chuẩn (`KAPPA = 0.5522847498`).
    """
    w = round(max(0.5, float(width_mm)), 3)
    h = round(max(0.5, float(height_mm)), 3)

    if shape == "rectangle":
        p0 = (0.0, 0.0)
        p1 = (w, 0.0)
        p2 = (w, h)
        p3 = (0.0, h)
        subpath = BezierSubpath(
            start=p0,
            segments=[
                _line_segment(p0, p1),
                _line_segment(p1, p2),
                _line_segment(p2, p3),
                _line_segment(p3, p0),
            ],
            closed=True,
        )
        poly = np.array([p0, p1, p2, p3], dtype=np.float64)
        return subpath, poly

    # `circle` (w == h) hoặc `ellipse` (w × h)
    rx = w * 0.5
    ry = h * 0.5
    cx = rx
    cy = ry
    kx = rx * KAPPA
    ky = ry * KAPPA

    top = (round(cx, 3), 0.0)
    right = (round(w, 3), round(cy, 3))
    bottom = (round(cx, 3), round(h, 3))
    left = (0.0, round(cy, 3))

    subpath = BezierSubpath(
        start=top,
        segments=[
            CubicSegment(
                cp1=(round(cx + kx, 3), 0.0),
                cp2=(round(w, 3), round(cy - ky, 3)),
                end=right,
            ),
            CubicSegment(
                cp1=(round(w, 3), round(cy + ky, 3)),
                cp2=(round(cx + kx, 3), round(h, 3)),
                end=bottom,
            ),
            CubicSegment(
                cp1=(round(cx - kx, 3), round(h, 3)),
                cp2=(0.0, round(cy + ky, 3)),
                end=left,
            ),
            CubicSegment(
                cp1=(0.0, round(cy - ky, 3)),
                cp2=(round(cx - kx, 3), 0.0),
                end=top,
            ),
        ],
        closed=True,
    )

    angles = np.linspace(0.0, 2.0 * math.pi, 36, endpoint=False)
    poly = np.column_stack([cx + rx * np.cos(angles), cy + ry * np.sin(angles)])
    return subpath, poly
