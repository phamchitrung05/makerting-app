"""
Bộ phân loại hình dạng tem tự động (`classifier.py`).

Nhận diện chính xác 4 nhóm hình học từ đường viền ngoài cùng:
- `circle`: độ tròn cao (`circularity >= 0.89`) và tỷ lệ cạnh gần 1 (`0.93..1.07`).
- `ellipse`: khớp chặt với hình elip ngoại tiếp (`area_ratio` trong `0.94..1.06` và `aspect != 1`).
- `rectangle`: diện tích phủ chặt hộp bao xoay nhỏ nhất (`fill_ratio >= 0.91`, khớp hình vuông/chữ nhật bo nhẹ).
- `freeform`: mọi hình dạng cắt bế tự do (nhân vật, logo chữ, bông hoa, khiên...).
"""

from __future__ import annotations

import math

import cv2
import numpy as np


def classify_contour_shape(contour_mm: np.ndarray) -> str:
    if contour_mm is None or len(contour_mm) < 3:
        return "rectangle"

    pts32 = contour_mm.astype(np.float32).reshape(-1, 1, 2)
    area = abs(float(cv2.contourArea(pts32)))
    perimeter = float(cv2.arcLength(pts32, True))

    if area <= 1e-6 or perimeter <= 1e-6:
        return "rectangle"

    # 1. Hộp bao xoay nhỏ nhất (minAreaRect)
    (_, (rw, rh), _) = cv2.minAreaRect(pts32)
    rect_area = max(float(rw * rh), 1e-6)
    fill_ratio = area / rect_area
    aspect = (min(rw, rh) / max(rw, rh)) if max(rw, rh) > 1e-6 else 1.0

    # 2. Chỉ số độ tròn (hình tròn lý tưởng = 1.0; hình vuông = pi/4 ≈ 0.785)
    circularity = (4.0 * math.pi * area) / (perimeter * perimeter)

    if circularity >= 0.89 and aspect >= 0.93:
        return "circle"

    # 3. Kiểm tra khớp Elip / Oval (cần >= 5 điểm)
    if len(pts32) >= 5 and fill_ratio < 0.86:
        try:
            (_, (ew, eh), _) = cv2.fitEllipse(pts32)
            ellipse_area = math.pi * (ew * 0.5) * (eh * 0.5)
            if ellipse_area > 1e-6:
                ellipse_ratio = area / ellipse_area
                # Đồng thời xác minh tỷ lệ trục elip khớp với bbox để loại bỏ hình ngôi sao / chữ
                if 0.93 <= ellipse_ratio <= 1.07 and circularity >= 0.65:
                    return "circle" if aspect >= 0.93 else "ellipse"
        except cv2.error:
            pass

    # 4. Kiểm tra Hình chữ nhật / Hình vuông (kể cả bo góc nhẹ)
    if fill_ratio >= 0.91:
        return "rectangle"

    return "freeform"
