"""
Xử lý vùng khuyết góc (`keepout_rects`, vd 4 góc dấu bon đọc từ `Assist Layer`) cho bộ bình bài.

Giúp thuật toán tận dụng trọn chiều rộng hữu dụng của `Assist Layer` (vd `325 × 415 mm`
thay vì cắt cứng `306 × 415 mm`) trong khi cam kết 100% không có tem nào chạm vào dấu bon.
"""

from __future__ import annotations

import math

import numpy as np
from shapely.geometry import Polygon, box as shapely_box

from app.features.imposition.services.nesting.models import Placement, SafeBox


def _rect_intersects_rect(
    ax0: float,
    ay0: float,
    ax1: float,
    ay1: float,
    bx0: float,
    by0: float,
    bx1: float,
    by1: float,
    tol: float = 1e-3,
) -> bool:
    return not (ax1 <= bx0 + tol or ax0 >= bx1 - tol or ay1 <= by0 + tol or ay0 >= by1 - tol)


def _placed_freeform_polygon(
    polygon_mm: np.ndarray,
    p: Placement,
) -> Polygon | None:
    """Đưa đa giác gốc `[0..w0, 0..h0]` về đúng vị trí và góc xoay của `Placement` trên tờ giấy."""
    if polygon_mm.ndim != 2 or polygon_mm.shape[1] != 2 or len(polygon_mm) < 3:
        return None
    w0 = float(polygon_mm[:, 0].max() - polygon_mm[:, 0].min())
    h0 = float(polygon_mm[:, 1].max() - polygon_mm[:, 1].min())
    if w0 <= 1e-6 or h0 <= 1e-6:
        return None

    cx0 = float(polygon_mm[:, 0].min()) + w0 * 0.5
    cy0 = float(polygon_mm[:, 1].min()) + h0 * 0.5
    centered = polygon_mm - np.array([cx0, cy0], dtype=np.float64)

    rad = math.radians(p.rotation_deg)
    c, s = math.cos(rad), math.sin(rad)
    rot = np.array([[c, -s], [s, c]], dtype=np.float64)
    placed = centered @ rot.T + np.array([p.center_x_mm, p.center_y_mm], dtype=np.float64)
    try:
        poly = Polygon(placed)
        if not poly.is_valid:
            poly = poly.buffer(0)
        return None if poly.is_empty else poly
    except Exception:
        return None


def placement_hits_keepout(
    p: Placement,
    keepout: SafeBox,
    shape: str,
    tol: float = 1e-3,
    polygon_mm: np.ndarray | None = None,
) -> bool:
    """Kiểm tra chính xác 1 con tem (tròn / elip / đa giác bế theo viền / chữ nhật) có chạm vào ô khuyết `keepout` không."""
    px0, py0 = p.x_mm, p.y_mm
    px1, py1 = p.x_mm + p.width_mm, p.y_mm + p.height_mm
    kx0, ky0 = keepout.x, keepout.y
    kx1, ky1 = keepout.x + keepout.width, keepout.y + keepout.height

    if not _rect_intersects_rect(px0, py0, px1, py1, kx0, ky0, kx1, ky1, tol=tol):
        return False

    if shape == "circle":
        cx = p.center_x_mm
        cy = p.center_y_mm
        r = min(p.width_mm, p.height_mm) * 0.5
        nx = min(max(cx, kx0), kx1)
        ny = min(max(cy, ky0), ky1)
        return math.hypot(cx - nx, cy - ny) < (r - tol)

    if shape == "ellipse":
        cx = p.center_x_mm
        cy = p.center_y_mm
        rx = max(1e-6, p.width_mm * 0.5)
        ry = max(1e-6, p.height_mm * 0.5)
        uk0, uk1 = (kx0 - cx) / rx, (kx1 - cx) / rx
        vk0, vk1 = (ky0 - cy) / ry, (ky1 - cy) / ry
        nu = min(max(0.0, uk0), uk1)
        nv = min(max(0.0, vk0), vk1)
        norm_tol = tol / max(rx, ry, 1.0)
        return math.hypot(nu, nv) < (1.0 - norm_tol)

    if shape == "freeform" and polygon_mm is not None:
        placed_poly = _placed_freeform_polygon(polygon_mm, p)
        if placed_poly is not None:
            k_box = shapely_box(kx0 + tol, ky0 + tol, kx1 - tol, ky1 - tol)
            return bool(placed_poly.intersects(k_box))

    return True


def filter_placements_for_keepouts(
    placements: list[Placement],
    keepouts: list[SafeBox],
    shape: str,
    polygon_mm: np.ndarray | None = None,
) -> list[Placement]:
    """Loại bỏ các vị trí tem chạm vào bất kỳ ô khuyết `keepouts` nào."""
    if not keepouts or not placements:
        return placements
    return [
        p
        for p in placements
        if not any(placement_hits_keepout(p, k, shape, polygon_mm=polygon_mm) for k in keepouts)
    ]


def _box_clear_of_keepouts(box: SafeBox, keepouts: list[SafeBox]) -> bool:
    bx0, by0 = box.x, box.y
    bx1, by1 = box.x + box.width, box.y + box.height
    return all(
        not _rect_intersects_rect(bx0, by0, bx1, by1, k.x, k.y, k.x + k.width, k.y + k.height)
        for k in keepouts
    )


def compute_inscribed_inner_boxes(outer: SafeBox, keepouts: list[SafeBox]) -> list[SafeBox]:
    """
    Sinh tối đa 2 hình chữ nhật nội tiếp không khuyết bên trong `outer`:
    - Dải dọc (`vertical_strip`): co mép trái/phải vào trong qua các khuyết 2 bên (vd `306 × 415 mm`).
    - Dải ngang (`horizontal_strip`): co mép trên/dưới vào trong qua các khuyết trên/dưới (vd `325 × 396 mm`).
    """
    if not keepouts:
        return []

    ox0, oy0 = outer.x, outer.y
    ox1, oy1 = outer.x + outer.width, outer.y + outer.height
    mid_x = (ox0 + ox1) * 0.5
    mid_y = (oy0 + oy1) * 0.5

    # 1. Co mép trái/phải
    vx0, vx1 = ox0, ox1
    # 2. Co mép trên/dưới
    hy0, hy1 = oy0, oy1

    for k in keepouts:
        kx0, ky0 = k.x, k.y
        kx1, ky1 = k.x + k.width, k.y + k.height
        if not _rect_intersects_rect(ox0, oy0, ox1, oy1, kx0, ky0, kx1, ky1):
            continue

        if (kx0 + kx1) * 0.5 < mid_x:
            vx0 = max(vx0, kx1)
        else:
            vx1 = min(vx1, kx0)

        if (ky0 + ky1) * 0.5 < mid_y:
            hy0 = max(hy0, ky1)
        else:
            hy1 = min(hy1, ky0)

    boxes: list[SafeBox] = []
    if vx1 - vx0 >= 10.0:
        vbox = SafeBox(x=round(vx0, 4), y=round(oy0, 4), width=round(vx1 - vx0, 4), height=round(outer.height, 4))
        if _box_clear_of_keepouts(vbox, keepouts):
            boxes.append(vbox)

    if hy1 - hy0 >= 10.0:
        hbox = SafeBox(x=round(ox0, 4), y=round(hy0, 4), width=round(outer.width, 4), height=round(hy1 - hy0, 4))
        if _box_clear_of_keepouts(hbox, keepouts) and hbox not in boxes:
            boxes.append(hbox)

    return boxes


def usable_area_without_keepouts(outer: SafeBox, keepouts: list[SafeBox]) -> float:
    """Tính diện tích thực của vùng `outer` sau khi trừ phần giao với các `keepouts`."""
    if not keepouts:
        return outer.area

    ox0, oy0 = outer.x, outer.y
    ox1, oy1 = outer.x + outer.width, outer.y + outer.height
    cut_area = 0.0
    for k in keepouts:
        ix0 = max(ox0, k.x)
        iy0 = max(oy0, k.y)
        ix1 = min(ox1, k.x + k.width)
        iy1 = min(oy1, k.y + k.height)
        if ix1 > ix0 and iy1 > iy0:
            cut_area += (ix1 - ix0) * (iy1 - iy0)

    return max(1.0, outer.area - cut_area)
