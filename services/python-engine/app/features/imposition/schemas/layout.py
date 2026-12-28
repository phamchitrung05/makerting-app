"""Pydantic schemas cho endpoint thuật toán bình bài thuần số học (`/layout/calculate`)."""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, Field, model_validator

ShapeType = Literal["rectangle", "circle", "ellipse", "freeform"]
DimensionMode = Literal["cut_size", "artwork_size", "fit_box"]
LayoutMode = Literal[
    "auto",
    "grid_0",
    "grid_90",
    "guillotine_2block",
    "circle_grid",
    "honeycomb_h",
    "honeycomb_v",
    "honeycomb_var_h",
    "honeycomb_var_v",
    "freeform_pair_180",
]
MultiItemPolicy = Literal["separate_sheets", "combined_sheets"]
SnakeAxis = Literal["column", "row"]
CutlineStyle = Literal["per_item", "shared_grid"]


class BoxMM(BaseModel):
    x: float = Field(..., ge=0)
    y: float = Field(..., ge=0)
    width: float = Field(..., gt=0)
    height: float = Field(..., gt=0)


class SheetSpec(BaseModel):
    width_mm: float = Field(default=330.0, gt=0, le=2000.0)
    height_mm: float = Field(default=420.0, gt=0, le=2000.0)
    margin_top_mm: float = Field(default=2.5, ge=0)
    margin_right_mm: float = Field(default=12.0, ge=0)
    margin_bottom_mm: float = Field(default=2.5, ge=0)
    margin_left_mm: float = Field(default=12.0, ge=0)
    safe_box_mm: BoxMM | None = Field(
        default=None,
        description="Nếu truyền, ưu tiên dùng trực tiếp vùng an toàn đọc từ phôi PDF bon.",
    )
    keepout_rects_mm: list[BoxMM] = Field(
        default_factory=list,
        description="Các ô khuyết góc cần né bên trong vùng an toàn (vd 4 góc dấu bon đọc từ Assist Layer).",
    )

    @model_validator(mode="after")
    def validate_usable_area(self) -> "SheetSpec":
        if self.safe_box_mm is not None:
            if (
                self.safe_box_mm.x + self.safe_box_mm.width > self.width_mm + 1e-6
                or self.safe_box_mm.y + self.safe_box_mm.height > self.height_mm + 1e-6
            ):
                raise ValueError("safe_box_mm vượt quá kích thước khổ giấy.")
            return self

        if self.margin_left_mm + self.margin_right_mm >= self.width_mm:
            raise ValueError("Tổng lề trái/phải lớn hơn hoặc bằng chiều rộng giấy.")
        if self.margin_top_mm + self.margin_bottom_mm >= self.height_mm:
            raise ValueError("Tổng lề trên/dưới lớn hơn hoặc bằng chiều cao giấy.")
        return self


class ItemSpec(BaseModel):
    shape: ShapeType = "rectangle"
    width_mm: float = Field(..., gt=0, le=2000.0)
    height_mm: float | None = Field(default=None, gt=0, le=2000.0)
    offset_mm: float = Field(default=0.0, ge=-5.0, le=20.0)
    bleed_mm: float = Field(default=0.0, ge=0.0, le=10.0)
    dimension_mode: DimensionMode = "cut_size"
    contour_polygon_mm: list[list[float]] | None = Field(
        default=None,
        description="Đa giác đường bế (mm) tùy chọn cho chế độ `freeform` để kích hoạt ghép cặp 180°.",
    )

    @model_validator(mode="after")
    def normalize_height(self) -> "ItemSpec":
        if self.height_mm is None:
            self.height_mm = self.width_mm
        elif self.shape == "circle":
            self.height_mm = self.width_mm
        return self


class MultiItemRequest(BaseModel):
    label: str = Field(..., min_length=1, max_length=120)
    quantity: int = Field(..., ge=1, le=10_000_000)


class LayoutCalculateRequest(BaseModel):
    sheet: SheetSpec = Field(default_factory=SheetSpec)
    item: ItemSpec
    gap_x_mm: float = Field(default=2.0, ge=0.0, le=50.0)
    gap_y_mm: float = Field(default=2.0, ge=0.0, le=50.0)
    layout_mode: LayoutMode = "auto"
    allow_rotation: bool = True
    allow_guillotine: bool = True
    center_block: bool = True
    snake_axis: SnakeAxis = "column"
    quantity: int | None = Field(default=None, ge=1, le=10_000_000)
    items: list[MultiItemRequest] | None = None
    equal_set_count: int | None = Field(default=None, ge=1, le=1000)
    equal_sets_quantity: int | None = Field(default=None, ge=1, le=10_000_000)
    multi_item_policy: MultiItemPolicy = "separate_sheets"
    include_placements: bool = True
    cutline_style: CutlineStyle = "per_item"
    cutline_overcut_mm: float = Field(
        default=0.0,
        ge=0.0,
        le=5.0,
        description="Độ kéo dài cắt quá mép đầu ngoài (mm) cho chế độ Đường bế liền (`shared_grid`).",
    )


class SharedCutLineOut(BaseModel):
    x1_mm: float
    y1_mm: float
    x2_mm: float
    y2_mm: float
    orientation: Literal["horizontal", "vertical"]


class PlacementOut(BaseModel):
    index: int
    cut_order: int
    x_mm: float
    y_mm: float
    center_x_mm: float
    center_y_mm: float
    width_mm: float
    height_mm: float
    rotation_deg: float
    row: int
    col: int


class StrategyCandidateOut(BaseModel):
    strategy: str
    items_per_sheet: int
    utilization_percent: float


class ItemSheetBreakdownOut(BaseModel):
    label: str
    requested_qty: int
    items_per_sheet: int
    sheets_needed: int
    actual_qty: int
    surplus_qty: int


class SheetPlanOut(BaseModel):
    mode: Literal["single", "equal_set", "multi_item"]
    multi_item_policy: MultiItemPolicy
    total_requested_items: int
    total_sheets: int
    total_actual_items: int
    total_surplus_items: int
    waste_percent: float
    breakdown: list[ItemSheetBreakdownOut] = Field(default_factory=list)


class EffectiveItemOut(BaseModel):
    shape: ShapeType
    width_mm: float
    height_mm: float


class LayoutCalculateResponse(BaseModel):
    ok: bool = True
    elapsed_ms: float
    sheet_mm: dict[str, float]
    safe_box_mm: BoxMM
    effective_item_mm: EffectiveItemOut
    selected_strategy: str
    items_per_sheet: int
    utilization_percent: float
    safe_area_utilization_percent: float
    used_bbox_mm: BoxMM | None = None
    candidates: list[StrategyCandidateOut] = Field(default_factory=list)
    plan: SheetPlanOut
    placements: list[PlacementOut] = Field(default_factory=list)
    cutline_style: CutlineStyle = "per_item"
    cutline_overcut_mm: float = 0.0
    shared_cut_lines: list[SharedCutLineOut] = Field(default_factory=list)
