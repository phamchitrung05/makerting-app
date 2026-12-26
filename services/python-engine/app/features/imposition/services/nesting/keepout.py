"""
Xử lý vùng khuyết góc (`keepout_rects`, vd 4 góc dấu bon đọc từ `Assist Layer`) cho bộ bình bài.

Giúp thuật toán tận dụng trọn chiều rộng hữu dụng của `Assist Layer` (vd `325 × 415 mm`
thay vì cắt cứng `306 × 415 mm`) trong khi cam kết 100% không có tem nào chạm vào dấu bon.
"""

from __future__ import annotations

import math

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


def placement_hits_keepout(
    p: Placement,
    keepout: SafeBox,
    shape: str,
    tol: float = 1e-3,
) -> bool:
    """Kiểm tra chính xác 1 con tem (hình tròn / elip / chữ nhật) có chạm vào ô khuyết `keepout` không."""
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

    return True


def filter_placements_for_keepouts(
    placements: list[Placement],
    keepouts: list[SafeBox],
    shape: str,
) -> list[Placement]:
    """Loại bỏ các vị trí tem chạm vào bất kỳ ô khuyết `keepouts` nào."""
    if not keepouts or not placements:
        return placements
    return [p for p in placements if not any(placement_hits_keepout(p, k, shape) for k in keepouts)]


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
