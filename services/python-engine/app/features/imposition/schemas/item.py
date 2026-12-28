"""Pydantic schemas cho endpoint phân tích ảnh tem & trích đường bế (`/items/analyze`)."""

from __future__ import annotations

from typing import Literal

from pydantic import BaseModel, Field

BgRemovalMode = Literal["none", "flood_fill", "ai_rembg"]
DimensionMode = Literal["cut_size", "artwork_size", "fit_box"]
CutMode = Literal["single_outer", "split_objects"]
CutShape = Literal["auto", "circle", "rectangle", "ellipse", "freeform"]
BorderSizeMode = Literal["keep_size", "expand"]
DpiStatus = Literal["good", "medium", "low"]
DetectedShape = Literal["rectangle", "circle", "ellipse", "freeform"]
IssueSeverity = Literal["warning", "blocking"]


class ItemAnalyzeRequest(BaseModel):
    source_path: str = Field(..., min_length=1, description="Đường dẫn ảnh gốc trong path-jail.")
    output_processed_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh PNG đã tách nền & cắt sát (trong path-jail).",
    )
    output_studio_preview_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh preview gọn nhẹ (WebP <= 640px) phục vụ hiển thị nhanh trên Studio.",
    )
    output_mask_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu mask nhị phân 1-kênh (PNG) phục vụ tính đường bế & sửa cọ tay.",
    )
    cached_processed_path: str | None = Field(
        default=None,
        description="Đường dẫn ảnh đã tách nền sẵn; khi đi kèm `cached_mask_path` sẽ bỏ qua bước tách nền.",
    )
    cached_mask_path: str | None = Field(
        default=None,
        description="Đường dẫn mask nhị phân sẵn có để tính lại đường bế tức thì (< 15ms) không chạy lại tách nền.",
    )
    output_bleed_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh PNG đã bù tràn lề Outward Bleed phục vụ in (nếu bleed_mm > 0).",
    )
    generate_bleed: bool = Field(
        default=True,
        description="Tắt khi chỉnh thông số trên Studio để tính đường bế tức thì (< 80ms); ảnh tràn lề sẽ sinh tự động lúc Xuất PDF.",
    )
    max_working_dpi: float = Field(
        default=0.0,
        ge=0.0,
        le=1200.0,
        description="Giới hạn DPI làm việc thông minh cho ảnh quá lớn (0 = giữ nguyên pixel gốc; >0 = thu mượt về max(2400px, kích_thước_in * DPI)).",
    )
    output_client_preview_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh PNG duyệt khách (bản sạch không đường dao).",
    )
    output_tech_proof_path: str | None = Field(
        default=None,
        description="Đường dẫn lưu ảnh PNG duyệt kỹ thuật (có đường bế hồng + thông số kích thước mm).",
    )
    generate_proofs: bool = Field(
        default=False,
        description="Bật để tự sinh 2 ảnh PNG duyệt khách/kỹ thuật trong cùng 1 lần phân tích.",
    )
    bg_removal_mode: BgRemovalMode = "flood_fill"
    bg_tolerance: int = Field(default=15, ge=0, le=80, description="Ngưỡng sai lệch màu nền (0..80).")
    bg_seed_color: str | None = Field(
        default=None,
        pattern=r"^#[0-9A-Fa-f]{6}$",
        description="Màu nền hex chọn bằng Color Picker (vd `#00ff00`) cho chế độ Flood-Fill.",
    )
    bg_seed_point: list[float] | None = Field(
        default=None,
        min_length=2,
        max_length=2,
        description="Tọa độ chấm màu chuẩn hóa `[x_norm, y_norm]` trong `[0..1]` trên ảnh gốc.",
    )
    remove_inner_holes: bool = Field(
        default=False,
        description="Công tắc tách thêm các lỗ trắng khép kín nằm bên trong hình.",
    )
    width_mm: float = Field(..., gt=1.0, le=2000.0)
    height_mm: float | None = Field(default=None, gt=1.0, le=2000.0)
    keep_aspect_ratio: bool = True
    dimension_mode: DimensionMode = "cut_size"
    cut_shape: CutShape = Field(
        default="auto",
        description="Hình dạng đường bế mục tiêu: `auto`/`freeform` bám viền đối tượng; `circle`/`rectangle`/`ellipse` dựng khuôn hình học chuẩn đồng tâm.",
    )
    cut_mode: CutMode = Field(
        default="single_outer",
        description="`single_outer`: hợp nhất đường bế ngoài cho 1 tem; `split_objects`: giữ rời từng đối tượng.",
    )
    offset_mm: float = Field(default=0.0, ge=-5.0, le=20.0)
    bleed_mm: float = Field(default=0.0, ge=0.0, le=10.0)
    border_mm: float = Field(
        default=0.0,
        ge=0.0,
        le=10.0,
        description="Độ dày lớp Gia viền nền đồng màu bọc quanh biên dạng tem (mm, 0 = tắt).",
    )
    border_color: str = Field(
        default="#FFFFFF",
        pattern=r"^#[0-9A-Fa-f]{6}$",
        description="Màu hex `#RRGGBB` của lớp Gia viền nền (chấm từ màu nền ảnh hoặc chọn tự do).",
    )
    border_size_mode: BorderSizeMode = Field(
        default="keep_size",
        description="`keep_size`: giữ đúng kích thước thành phẩm đã nhập (thu nhẹ ruột vào); `expand`: giữ nguyên ruột và cộng thêm viền ra ngoài.",
    )
    close_gap_mm: float = Field(
        default=0.0,
        ge=0.0,
        le=10.0,
        description="Đóng khe hở nhỏ (mm) trên bản sao mask nhị phân trước khi lấy biên, không làm biến dạng hình in.",
    )
    min_island_area_mm2: float = Field(
        default=0.25,
        ge=0.0,
        le=25.0,
        description="Ngưỡng lọc đốm nhiễu theo diện tích thực mm² (thấp hơn để giữ dấu chữ tiếng Việt).",
    )
    min_neck_mm: float = Field(
        default=1.5,
        ge=0.0,
        le=10.0,
        description="Ngưỡng cảnh báo cổ nối mảnh dễ rách khi bóc (mm); đặt 0 để tắt kiểm tra cổ hẹp.",
    )
    bezier_error_mm: float = Field(default=0.18, ge=0.03, le=2.0)


class BezierSegmentOut(BaseModel):
    cp1: list[float]
    cp2: list[float]
    end: list[float]


class BezierSubpathOut(BaseModel):
    start: list[float]
    segments: list[BezierSegmentOut]
    closed: bool = True


class CutlineIssueOut(BaseModel):
    code: str
    severity: IssueSeverity
    message: str
    x_mm: float | None = None
    y_mm: float | None = None


class CutlineValidationOut(BaseModel):
    valid: bool = True
    path_count: int = 0
    outer_path_count: int = 0
    hole_path_count: int = 0
    max_hausdorff_mm: float = 0.0
    bezier_fallback_applied: bool = False
    touches_image_edge: bool = False
    warnings: list[CutlineIssueOut] = Field(default_factory=list)
    blocking_errors: list[CutlineIssueOut] = Field(default_factory=list)


class ItemAnalyzeResponse(BaseModel):
    ok: bool = True
    elapsed_ms: float
    original_width_px: int
    original_height_px: int
    trim_width_px: int
    trim_height_px: int
    trim_bbox_px: dict[str, int] = Field(
        default_factory=lambda: {"x": 0, "y": 0, "width": 0, "height": 0},
        description="Vùng crop thực tế trên ảnh gốc sau chuẩn hóa hướng EXIF (px).",
    )
    dimension_mode: DimensionMode = "cut_size"
    cut_shape: CutShape = "freeform"
    cut_mode: CutMode = "single_outer"
    mm_per_px: float = 0.0
    artwork_width_mm: float
    artwork_height_mm: float
    cut_width_mm: float
    cut_height_mm: float
    effective_dpi: float
    dpi_status: DpiStatus
    dpi_warning: str | None = None
    detected_shape: DetectedShape
    processed_path: str
    studio_preview_path: str | None = None
    mask_path: str | None = None
    used_cached_mask: bool = False
    print_bleed_path: str | None = None
    bleed_pad_mm: float = 0.0
    border_mm: float = 0.0
    border_color: str = "#FFFFFF"
    border_size_mode: BorderSizeMode = "keep_size"
    client_preview_path: str | None = None
    tech_proof_path: str | None = None
    contour_polygon_mm: list[list[float]] | None = None
    contour_svg_path: str
    contour_viewbox_mm: dict[str, float]
    contour_origin_mm: dict[str, float] = Field(
        default_factory=lambda: {"x": 0.0, "y": 0.0},
        description="Tọa độ góc trên-trái của đường bế so với gốc (0, 0) của ảnh artwork đã trim (mm).",
    )
    bezier_paths: list[BezierSubpathOut] = Field(default_factory=list)
    path_count: int = 0
    outer_path_count: int = 0
    hole_path_count: int = 0
    anchor_count: int = 0
    validation: CutlineValidationOut = Field(default_factory=CutlineValidationOut)
