"""
Bù đường bế `PyclipperOffset` (`+/0/- mm`) đúng phân cấp biên ngoài/lỗ trong & `Outward Bleed` (`offset_bleed.py`).

- `apply_contour_offset_groups`: sử dụng `pyclipper.PyclipperOffset` với bo góc tròn `JT_ROUND`
  tại độ phân giải `0.001 mm` (`SCALE = 1000`, `arc_tolerance = 0.02 mm`):
  + Biên ngoài có hướng dương (`Area > 0`) → mở rộng khi `offset > 0`, thu hẹp khi `offset < 0`.
  + Lỗ bên trong có hướng âm (`Area < 0`) → co vào (chừa viền trắng bên trong lỗ) khi `offset > 0`,
    mở rộng (ăn nhẹ vào hình từ mép lỗ) khi `offset < 0`.
  + `cut_mode = "single_outer"`: hợp nhất tất cả đối tượng vào 1 lần offset (các chi tiết gần nhau
    nhỏ hơn `2 × offset` tự động nối liền; bỏ hốc rỗng phát sinh nếu `include_holes = False`).
  + `cut_mode = "split_objects"`: offset riêng từng đối tượng độc lập.
- `generate_outward_bleed_rgba`: mở rộng viền màu ngoài cùng ra thêm `+bleed_mm`
  bằng distance-transform nearest opaque pixel (giữ 100% sắc nét nội dung gốc bên trong).
"""

from __future__ import annotations

import math
from dataclasses import dataclass

import cv2
import numpy as np
import pyclipper

from app.features.imposition.services.contour.extractor import ExtractedContourGroup

CLIPPER_SCALE = 1000.0  # 1 mm = 1000 đơn vị nguyên (độ chính xác 0.001 mm)


@dataclass
class OffsetContourPath:
    """Một vòng cắt kín sau khi offset kèm cờ phân biệt biên ngoài (`False`) hay lỗ trong (`True`)."""

    points_mm: np.ndarray
    is_hole: bool = False


def _polygon_area_mm2(pts: np.ndarray) -> float:
    if len(pts) < 3:
        return 0.0
    x = pts[:, 0]
    y = pts[:, 1]
    return 0.5 * float(abs(np.dot(x, np.roll(y, -1)) - np.dot(y, np.roll(x, -1))))


def _to_clipper_path(poly_mm: np.ndarray, *, is_hole: bool) -> list[list[int]] | None:
    if len(poly_mm) < 3:
        return None
    scaled = [
        [int(round(float(x) * CLIPPER_SCALE)), int(round(float(y) * CLIPPER_SCALE))]
        for x, y in poly_mm
    ]
    area = pyclipper.Area(scaled)
    if abs(area) < 1.0:
        return None
    # Biên ngoài bắt buộc Area > 0; lỗ bên trong bắt buộc Area < 0 để Clipper offset đúng chiều
    if (not is_hole and area < 0) or (is_hole and area > 0):
        scaled.reverse()
    return scaled


def _execute_clipper_offset(
    groups: list[ExtractedContourGroup],
    offset_mm: float,
    *,
    include_holes: bool,
    min_area_mm2: float,
) -> list[OffsetContourPath]:
    pco = pyclipper.PyclipperOffset(arc_tolerance=0.02 * CLIPPER_SCALE)
    added = 0

    for grp in groups:
        outer_scaled = _to_clipper_path(grp.outer_mm, is_hole=False)
        if outer_scaled is not None:
            pco.AddPath(outer_scaled, pyclipper.JT_ROUND, pyclipper.ET_CLOSEDPOLYGON)
            added += 1

        if include_holes:
            for hole in grp.holes_mm:
                hole_scaled = _to_clipper_path(hole, is_hole=True)
                if hole_scaled is not None:
                    pco.AddPath(hole_scaled, pyclipper.JT_ROUND, pyclipper.ET_CLOSEDPOLYGON)
                    added += 1

    if added == 0:
        return []

    solution = pco.Execute(offset_mm * CLIPPER_SCALE)
    results: list[OffsetContourPath] = []
    for path in solution:
        if len(path) < 3:
            continue
        signed_area = pyclipper.Area(path)
        is_hole = signed_area < 0
        # Khi chỉ bế ngoài (`include_holes=False`), bỏ các hốc rỗng bên trong phát sinh khi 2 vùng nối vòng
        if is_hole and not include_holes:
            continue

        pts = np.array([[p[0] / CLIPPER_SCALE, p[1] / CLIPPER_SCALE] for p in path], dtype=np.float64)
        if _polygon_area_mm2(pts) >= min_area_mm2:
            results.append(OffsetContourPath(points_mm=pts, is_hole=is_hole))

    return results


def apply_contour_offset_groups(
    groups: list[ExtractedContourGroup],
    offset_mm: float,
    *,
    cut_mode: str = "single_outer",
    include_holes: bool = False,
    min_area_mm2: float = 0.25,
) -> list[OffsetContourPath]:
    """
    Dịch chuyển các nhóm contour ra ngoài (`+`) hoặc vào trong (`-`) theo đúng phân cấp ngoài/trong
    và chế độ gộp (`single_outer`) hoặc bế rời từng đối tượng (`split_objects`).
    """
    if not groups:
        return []

    if abs(offset_mm) < 1e-4:
        direct: list[OffsetContourPath] = []
        for grp in groups:
            direct.append(OffsetContourPath(points_mm=grp.outer_mm.copy(), is_hole=False))
            if include_holes:
                for hole in grp.holes_mm:
                    direct.append(OffsetContourPath(points_mm=hole.copy(), is_hole=True))
        return direct

    if cut_mode == "split_objects":
        out: list[OffsetContourPath] = []
        for grp in groups:
            out.extend(
                _execute_clipper_offset(
                    [grp],
                    offset_mm,
                    include_holes=include_holes,
                    min_area_mm2=min_area_mm2,
                )
            )
    else:
        out = _execute_clipper_offset(
            groups,
            offset_mm,
            include_holes=include_holes,
            min_area_mm2=min_area_mm2,
        )

    if not out:
        if offset_mm < 0:
            raise ValueError(
                f"Offset âm ({offset_mm} mm) quá lớn so với kích thước chi tiết khiến đường bế bị biến mất."
            )
        return [OffsetContourPath(points_mm=g.outer_mm.copy(), is_hole=False) for g in groups]

    # Sắp xếp biên ngoài lên trước (diện tích lớn → nhỏ), sau đó tới các lỗ con
    out.sort(key=lambda item: (item.is_hole, -_polygon_area_mm2(item.points_mm)))
    return out


def apply_contour_offset(
    contours_mm: list[np.ndarray],
    offset_mm: float,
    *,
    min_area_mm2: float = 0.25,
) -> list[np.ndarray]:
    """Wrapper tương thích ngược cho danh sách polygon phẳng."""
    groups = [ExtractedContourGroup(outer_mm=c) for c in contours_mm]
    paths = apply_contour_offset_groups(
        groups,
        offset_mm,
        cut_mode="single_outer",
        include_holes=False,
        min_area_mm2=min_area_mm2,
    )
    return [p.points_mm for p in paths]


def generate_outward_bleed_rgba(
    rgba: np.ndarray,
    artwork_width_mm: float,
    artwork_height_mm: float,
    bleed_mm: float,
) -> tuple[np.ndarray, float]:
    """
    Mở rộng canvas và kéo màu biên ngoài cùng ra thêm `bleed_mm` (`+1..2 mm`) cho tem full nền màu.

    Trả về `(bleed_rgba, actual_pad_mm)`:
    - Toàn bộ vùng ảnh gốc nằm chính giữa tại offset `(pad_px, pad_px)` và giữ nguyên 100% pixel gốc.
    - Vùng dải tràn lề `0 < dist <= bleed_px` nhận đúng màu pixel đục gần nhất của mép ngoài.
    """
    if bleed_mm <= 0.01:
        return rgba.copy(), 0.0

    h, w = rgba.shape[:2]
    px_per_mm_x = w / max(artwork_width_mm, 1e-6)
    px_per_mm_y = h / max(artwork_height_mm, 1e-6)
    px_per_mm = max(px_per_mm_x, px_per_mm_y)
    pad_px = max(1, int(math.ceil(bleed_mm * px_per_mm)))
    # Chặn an toàn tránh phình bộ nhớ nếu ảnh DPI quá cao
    pad_px = min(pad_px, 400)
    actual_pad_mm = round(pad_px / px_per_mm, 4)

    padded = cv2.copyMakeBorder(
        rgba,
        pad_px,
        pad_px,
        pad_px,
        pad_px,
        borderType=cv2.BORDER_CONSTANT,
        value=(0, 0, 0, 0),
    )

    alpha = padded[:, :, 3]
    opaque_mask = (alpha >= 200).astype(np.uint8)
    if not np.any(opaque_mask):
        return padded, actual_pad_mm

    inv_opaque = (1 - opaque_mask).astype(np.uint8)
    dist, labels = cv2.distanceTransformWithLabels(
        inv_opaque,
        cv2.DIST_L2,
        3,
        labelType=cv2.DIST_LABEL_PIXEL,
    )
    opaque_coords = np.argwhere(opaque_mask > 0)

    bleed_band = (opaque_mask == 0) & (dist <= float(pad_px) + 0.5)
    out = padded.copy()
    ys, xs = np.where(bleed_band)
    if ys.size > 0 and opaque_coords.size > 0:
        nearest_ids = labels[ys, xs] - 1
        valid = (nearest_ids >= 0) & (nearest_ids < len(opaque_coords))
        if np.any(valid):
            src_coords = opaque_coords[nearest_ids[valid]]
            out[ys[valid], xs[valid], :3] = padded[src_coords[:, 0], src_coords[:, 1], :3]
            out[ys[valid], xs[valid], 3] = 255

    # Bảo toàn tuyệt đối 100% pixel vùng hình gốc (không đè lên ảnh gốc bên trong)
    out[pad_px : pad_px + h, pad_px : pad_px + w] = np.where(
        rgba[:, :, 3:4] > 0,
        rgba,
        out[pad_px : pad_px + h, pad_px : pad_px + w],
    )

    return out, actual_pad_mm


def apply_outer_color_border_rgba(
    rgba: np.ndarray,
    border_px: int,
    border_rgb: tuple[int, int, int],
) -> np.ndarray:
    """
    Gia thêm 1 lớp nền đồng màu (`border_rgb`) ôm đều quanh đường biên đối tượng dày `border_px` pixel:
    - Dùng `cv2.distanceTransform(DIST_L2, DIST_MASK_PRECISE)` tạo góc bo tròn & viền siêu mịn quanh
      mọi biên dạng (chữ nhật bo góc, tròn, elip, bế theo viền).
    - Khử răng cưa mép ngoài `±0.5 px` và ghép hình gốc lên trên theo chuẩn Porter-Duff `source-over`
      để mép ảnh gốc hòa mượt vào nền gia viền, không tạo quầng đen/trắng ở đường tiếp giáp.
    """
    if border_px <= 0:
        return rgba.copy()

    pad = min(int(border_px), 400) + 2
    padded = cv2.copyMakeBorder(
        rgba,
        pad,
        pad,
        pad,
        pad,
        borderType=cv2.BORDER_CONSTANT,
        value=(0, 0, 0, 0),
    )

    alpha = padded[:, :, 3]
    fg = (alpha > 127).astype(np.uint8)
    if not np.any(fg):
        return rgba.copy()

    inv_fg = (1 - fg).astype(np.uint8)
    dist = cv2.distanceTransform(inv_fg, cv2.DIST_L2, cv2.DIST_MASK_PRECISE)

    # Lớp nền gia viền phủ kín cả bên trong đối tượng lẫn dải ngoài rộng `border_px` (chống khe hở bán trong suốt ở mép)
    dst_a = np.clip((float(border_px) + 0.5) - dist, 0.0, 1.0).astype(np.float32)
    src_a = (alpha.astype(np.float32) / 255.0)
    src_rgb = padded[:, :, :3].astype(np.float32)

    out_a = src_a + dst_a * (1.0 - src_a)
    border_color_arr = np.array(border_rgb, dtype=np.float32).reshape(1, 1, 3)

    safe_a = np.where(out_a > 1e-6, out_a, 1.0)[..., None]
    out_rgb = (
        src_rgb * src_a[..., None]
        + border_color_arr * (dst_a * (1.0 - src_a))[..., None]
    ) / safe_a
    out_rgb = np.where(out_a[..., None] > 1e-6, out_rgb, 0.0)

    out = np.empty_like(padded)
    out[:, :, :3] = np.clip(np.round(out_rgb), 0.0, 255.0).astype(np.uint8)
    out[:, :, 3] = np.clip(np.round(out_a * 255.0), 0.0, 255.0).astype(np.uint8)
    return out
