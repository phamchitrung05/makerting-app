"""Pydantic schemas cho endpoint phân tích ảnh tem & trích đường bế (`/items/analyze`)."""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, Field

BgRemovalMode = Literal["none", "flood_fill"]
DimensionMode = Literal["cut_size", "artwork_size"]
DpiStatus = Literal["good", "medium", "low"]
DetectedShape = Literal["rectangle", "circle", "ellipse", "freeform"]


class ItemAnalyzeRequest(BaseModel):
    source_path: str = Field(..., min_length=1, description="Đường dẫn ảnh gốc trong path-jail.")
    output_processed_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh PNG đã tách nền & cắt sát (trong path-jail).",
    )
    output_bleed_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh PNG đã bù tràn lề Outward Bleed phục vụ in (nếu bleed_mm > 0).",
    )
    bg_removal_mode: BgRemovalMode = "flood_fill"
    bg_tolerance: int = Field(default=15, ge=0, le=80, description="Ngưỡng sai lệch màu nền (0..80).")
    remove_inner_holes: bool = Field(
        default=False,
        description="Công tắc tách thêm các lỗ trắng khép kín nằm bên trong hình.",
    )
    width_mm: float = Field(..., gt=1.0, le=2000.0)
    height_mm: float | None = Field(default=None, gt=1.0, le=2000.0)
    keep_aspect_ratio: bool = True
    dimension_mode: DimensionMode = "cut_size"
    offset_mm: float = Field(default=0.0, ge=-5.0, le=20.0)
    bleed_mm: float = Field(default=0.0, ge=0.0, le=10.0)
    bezier_error_mm: float = Field(default=0.18, ge=0.03, le=2.0)


class BezierSegmentOut(BaseModel):
    cp1: list[float]
    cp2: list[float]
    end: list[float]


class BezierSubpathOut(BaseModel):
    start: list[float]
    segments: list[BezierSegmentOut]
    closed: bool = True


class ItemAnalyzeResponse(BaseModel):
    ok: bool = True
    elapsed_ms: float
    original_width_px: int
    original_height_px: int
    trim_width_px: int
    trim_height_px: int
    artwork_width_mm: float
    artwork_height_mm: float
    cut_width_mm: float
    cut_height_mm: float
    effective_dpi: float
    dpi_status: DpiStatus
    dpi_warning: str | None = None
    detected_shape: DetectedShape
    processed_path: str
    print_bleed_path: str | None = None
    bleed_pad_mm: float = 0.0
    contour_svg_path: str
    contour_viewbox_mm: dict[str, float]
    contour_origin_mm: dict[str, float] = Field(
        default_factory=lambda: {"x": 0.0, "y": 0.0},
        description="Tọa độ góc trên-trái của đường bế so với gốc (0, 0) của ảnh artwork đã trim (mm).",
    )
    bezier_paths: list[BezierSubpathOut] = Field(default_factory=list)
    anchor_count: int = 0
