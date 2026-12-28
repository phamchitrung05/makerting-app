"""Pydantic schemas cho endpoint xuất file sản xuất PDF đa Layer + PLT + SVG (`/exports/generate`)."""

from __future__ import annotations

from typing import Any

from pydantic import BaseModel, Field

from app.features.imposition.schemas.item import BezierSubpathOut
from app.features.imposition.schemas.layout import CutlineStyle, PlacementOut, SharedCutLineOut


class ExportSheetItemSpec(BaseModel):
    """Mô tả 1 trang bình sản xuất (1 mẫu tem lặp lại trên tờ giấy kèm đường bế Bezier)."""

    item_id: int | None = Field(default=None, description="ID mẫu tem trong Laravel để ánh xạ file PDF xuất riêng.")
    label: str = Field(default="Mẫu 1", max_length=150)
    copies: int = Field(default=1, ge=1, le=10000)
    output_pdf_path: str | None = Field(
        default=None,
        description="Nếu truyền, xuất mẫu này thành 1 file PDF 1-Artboard 6-layer Illustrator độc lập (không gộp).",
    )
    image_path: str | None = Field(
        default=None,
        description="Đường dẫn ảnh PNG đã xử lý (hoặc ảnh tràn lề Outward Bleed) trong path-jail.",
    )
    artwork_width_mm: float = Field(..., gt=0)
    artwork_height_mm: float = Field(..., gt=0)
    cut_width_mm: float = Field(..., gt=0)
    cut_height_mm: float = Field(..., gt=0)
    bleed_mm: float = Field(
        default=0.0,
        ge=0.0,
        le=20.0,
        description="Thông số tràn lề mục tiêu (mm); nếu > 0 mà chưa có ảnh bleed sẵn, exporter tự sinh on-demand và lưu cache.",
    )
    bleed_pad_mm: float = Field(default=0.0, ge=0.0, le=20.0)
    bezier_paths: list[BezierSubpathOut] = Field(default_factory=list)
    placements: list[PlacementOut] = Field(default_factory=list)
    cutline_style: CutlineStyle = "per_item"
    cutline_overcut_mm: float = Field(default=0.0, ge=0.0, le=5.0)
    shared_cut_lines: list[SharedCutLineOut] = Field(default_factory=list)


class ExportGenerateRequest(BaseModel):
    sheet_width_mm: float = Field(default=330.0, gt=20.0, le=2000.0)
    sheet_height_mm: float = Field(default=420.0, gt=20.0, le=2000.0)
    template_pdf_path: str | None = Field(
        default=None,
        description="Đường dẫn phôi PDF chứa bon trong path-jail (vd `templates/bon-330x420-malibu.pdf`).",
    )
    plt_profile: dict[str, Any] = Field(default_factory=dict)
    cut_layer_config: dict[str, Any] = Field(default_factory=dict)
    marks: list[dict[str, Any]] = Field(default_factory=list)
    sheets: list[ExportSheetItemSpec] = Field(..., min_length=1)
    output_pdf_path: str = Field(..., min_length=1)
    output_plt_path: str | None = None
    output_svg_path: str | None = None


class SheetPdfExportOut(BaseModel):
    item_id: int | None = None
    label: str
    copies: int = 1
    pdf_path: str
    pdf_size_bytes: int
    total_cut_paths: int = 0


class ExportGenerateResponse(BaseModel):
    ok: bool = True
    elapsed_ms: float
    pdf_path: str
    pdf_size_bytes: int
    sheet_pdfs: list[SheetPdfExportOut] = Field(default_factory=list)
    plt_path: str | None = None
    plt_size_bytes: int | None = None
    svg_path: str | None = None
    svg_size_bytes: int | None = None
    page_count: int
    total_cut_paths: int
    form_xobject_count: int
