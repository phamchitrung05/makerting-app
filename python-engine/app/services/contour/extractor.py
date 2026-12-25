"""
Trích đường viền vector từ kênh alpha của ảnh tem (`extractor.py`).

- Dùng `cv2.findContours` (`RETR_CCOMP` khi bật tách lỗ trong, `RETR_EXTERNAL` khi chỉ lấy biên ngoài).
- Lọc bỏ các đốm nhiễu diện tích `< 0.5 mm²` (min_area_mm2) để tránh dao bế chém vụn decal.
- Quy đổi chính xác sang tọa độ milimét (`mm`) gắn theo kích thước hình in thật.
"""

from __future__ import annotations

import cv2
import numpy as np


def extract_contours_mm(
    alpha: np.ndarray,
    artwork_width_mm: float,
    artwork_height_mm: float,
    *,
    include_holes: bool = False,
    min_area_mm2: float = 0.5,
) -> list[np.ndarray]:
    """
    Trích danh sách đa giác đóng dạng `np.ndarray` shape `(N, 2)` theo đơn vị `mm`
    trong hệ tọa độ `[0..artwork_width_mm, 0..artwork_height_mm]`.
    """
    h, w = alpha.shape[:2]
    if h == 0 or w == 0:
        return []

    binary = (alpha > 127).astype(np.uint8) * 255

    # Đệm 2px đen xung quanh để vật thể chạm sát biên ảnh vẫn khép kín đường contour trọn vẹn
    padded = cv2.copyMakeBorder(binary, 2, 2, 2, 2, cv2.BORDER_CONSTANT, value=0)
    mode = cv2.RETR_CCOMP if include_holes else cv2.RETR_EXTERNAL
    contours, _hierarchy = cv2.findContours(padded, mode, cv2.CHAIN_APPROX_NONE)

    if not contours:
        # Fallback về khung chữ nhật bao toàn ảnh nếu ảnh đục hoàn toàn
        return [
            np.array(
                [
                    [0.0, 0.0],
                    [artwork_width_mm, 0.0],
                    [artwork_width_mm, artwork_height_mm],
                    [0.0, artwork_height_mm],
                ],
                dtype=np.float64,
            )
        ]

    sx = artwork_width_mm / float(max(w - 1, 1))
    sy = artwork_height_mm / float(max(h - 1, 1))
    pixel_area_mm2 = (artwork_width_mm / float(w)) * (artwork_height_mm / float(h))
    min_area_px = max(4.0, min_area_mm2 / max(pixel_area_mm2, 1e-9))

    results: list[tuple[float, np.ndarray]] = []
    for cnt in contours:
        area_px = abs(cv2.contourArea(cnt))
        if area_px < min_area_px:
            continue

        pts = cnt.reshape(-1, 2).astype(np.float64) - 2.0
        pts[:, 0] = np.clip(pts[:, 0], 0.0, float(max(w - 1, 1))) * sx
        pts[:, 1] = np.clip(pts[:, 1], 0.0, float(max(h - 1, 1))) * sy
        if len(pts) >= 3:
            results.append((area_px, pts))

    if not results:
        return [
            np.array(
                [
                    [0.0, 0.0],
                    [artwork_width_mm, 0.0],
                    [artwork_width_mm, artwork_height_mm],
                    [0.0, artwork_height_mm],
                ],
                dtype=np.float64,
            )
        ]

    # Sắp xếp đường viền lớn nhất đứng đầu (biên ngoài chính)
    results.sort(key=lambda pair: pair[0], reverse=True)
    return [pts for _, pts in results]
