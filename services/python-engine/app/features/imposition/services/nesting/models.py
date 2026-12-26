"""Mô hình dữ liệu nội bộ nhẹ cho các thuật toán bình bài (`nesting`)."""

from __future__ import annotations

from dataclasses import dataclass, field


@dataclass(frozen=True)
class SafeBox:
    x: float
    y: float
    width: float
    height: float

    @property
    def area(self) -> float:
        return self.width * self.height


@dataclass
class Placement:
    x_mm: float
    y_mm: float
    width_mm: float
    height_mm: float
    rotation_deg: float = 0.0
    row: int = 0
    col: int = 0
    index: int = 0
    cut_order: int = 0

    @property
    def center_x_mm(self) -> float:
        return self.x_mm + self.width_mm * 0.5

    @property
    def center_y_mm(self) -> float:
        return self.y_mm + self.height_mm * 0.5


@dataclass
class LayoutCandidate:
    strategy: str
    placements: list[Placement] = field(default_factory=list)
    priority: int = 0  # Giá trị nhỏ hơn được ưu tiên khi bằng số lượng con/tờ
    dropped_count: int = 0  # Số con bị cắt bỏ do chạm vùng khuyết góc (ưu tiên 0 khi bằng số lượng)

    @property
    def count(self) -> int:
        return len(self.placements)
