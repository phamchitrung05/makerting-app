"""
Bù đường bế `PyclipperOffset` (`+/0/- mm`) & mở rộng tràn lề `Outward Bleed` (`offset_bleed.py`).

- `apply_contour_offset`: sử dụng `pyclipper.PyclipperOffset` với bo góc tròn `JT_ROUND`
  tại độ phân giải `0.001 mm` (`SCALE = 1000`):
  + `offset_mm > 0`: tạo viền trắng bao quanh tem.
  + `offset_mm == 0`: cắt sát mép hình.
  + `offset_mm < 0` (vd `-0.15 mm`): ăn nhẹ vào trong để chống hở mép trắng.
- `generate_outward_bleed_rgba`: mở rộng viền màu ngoài cùng ra thêm `+bleed_mm`
  bằng distance-transform nearest opaque pixel (giữ 100% sắc nét nội dung gốc bên trong,
  chống lẹm trắng khi dao bế lệch cơ khí nhẹ trên tem full nền màu).
"""

from __future__ import annotations

import math

import cv2
import numpy as np
import pyclipper

CLIPPER_SCALE = 1000.0  # 1 mm = 1000 đơn vị nguyên (độ chính xác 0.001 mm)


def _polygon_area_mm2(pts: np.ndarray) -> float:
    if len(pts) < 3:
        return 0.0
    x = pts[:, 0]
    y = pts[:, 1]
    return 0.5 * float(abs(np.dot(x, np.roll(y, -1)) - np.dot(y, np.roll(x, -1))))


def apply_contour_offset(
    contours_mm: list[np.ndarray],
    offset_mm: float,
    *,
    min_area_mm2: float = 0.5,
) -> list[np.ndarray]:
    """Dịch chuyển toàn bộ tập đường contour ra ngoài (`+`) hoặc vào trong (`-`) bằng `PyclipperOffset`."""
    if not contours_mm or abs(offset_mm) < 1e-4:
        return [c.copy() for c in contours_mm]

    pco = pyclipper.PyclipperOffset(arc_tolerance=0.05 * CLIPPER_SCALE)
    for poly in contours_mm:
        if len(poly) < 3:
            continue
        scaled = [[int(round(float(x) * CLIPPER_SCALE)), int(round(float(y) * CLIPPER_SCALE))] for x, y in poly]
        # Đảm bảo đường ngoài có hướng dương để PyclipperOffset mở rộng/thu hẹp nhất quán
        if pyclipper.Area(scaled) < 0:
            scaled.reverse()
        pco.AddPath(scaled, pyclipper.JT_ROUND, pyclipper.ET_CLOSEDPOLYGON)

    solution = pco.Execute(offset_mm * CLIPPER_SCALE)
    if not solution:
        return [c.copy() for c in contours_mm]

    out: list[np.ndarray] = []
    for path in solution:
        pts = np.array([[p[0] / CLIPPER_SCALE, p[1] / CLIPPER_SCALE] for p in path], dtype=np.float64)
        if len(pts) >= 3 and _polygon_area_mm2(pts) >= min_area_mm2:
            out.append(pts)

    if not out:
        return [c.copy() for c in contours_mm]

    out.sort(key=_polygon_area_mm2, reverse=True)
    return out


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
