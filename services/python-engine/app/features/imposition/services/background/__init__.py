"""Interface Strategy chuẩn cho lớp tách nền ảnh tem (`background/base.py`)."""

from __future__ import annotations

from abc import ABC, abstractmethod

import numpy as np


class BackgroundRemoverStrategy(ABC):
    """
    Hợp đồng trừu tượng cho bộ tách nền.
    Đợt này chỉ triển khai Tầng 1 (`EdgeFloodFillRemover`); Tầng 2 (AI) có thể
    cắm vào về sau qua chính interface này mà không phải sửa pipeline phân tích.
    """

    @abstractmethod
    def remove(
        self,
        rgba: np.ndarray,
        *,
        tolerance: int = 15,
        remove_inner_holes: bool = False,
    ) -> np.ndarray:
        """Nhận mảng ảnh `HxWx4` (`uint8`, RGBA) và trả về mảng RGBA đã tách nền."""
