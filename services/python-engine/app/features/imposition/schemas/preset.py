"""Pydantic schemas cho endpoint phân tích phôi khổ giấy `.pdf` bon & `.plt` (`/presets/inspect`)."""

from __future__ import annotations

from typing import Any

from pydantic import BaseModel, Field, model_validator

from app.features.imposition.schemas.layout import BoxMM


class PresetInspectRequest(BaseModel):
    template_pdf_path: str | None = Field(
        default=None,
        description="Đường dẫn tới file `.pdf` phôi bon trong path-jail.",
    )
    template_plt_path: str | None = Field(
        default=None,
        description="Đường dẫn tới file `.plt` cắt mẫu trong path-jail.",
    )
    extract_clean_pdf_path: str | None = Field(
        default=None,
        description="Nếu truyền, tự tách sạch hình tem/đường cắt cũ và lưu phôi bon trắng tại đây.",
    )

    @model_validator(mode="after")
    def validate_at_least_one_file(self) -> "PresetInspectRequest":
        if not (self.template_pdf_path and self.template_pdf_path.strip()) and not (
            self.template_plt_path and self.template_plt_path.strip()
        ):
            raise ValueError("Cần cung cấp ít nhất `template_pdf_path` hoặc `template_plt_path`.")
        return self


class RegistrationMarkOut(BaseModel):
    corner: str
    x_mm: float
    y_mm: float
    diameter_mm: float


class MarginsOut(BaseModel):
    top_mm: float
    right_mm: float
    bottom_mm: float
    left_mm: float


class PresetInspectResponse(BaseModel):
    ok: bool = True
    width_mm: float
    height_mm: float
    margins_mm: MarginsOut
    safe_box_mm: BoxMM
    keepout_rects_mm: list[BoxMM] = Field(default_factory=list)
    marks: list[RegistrationMarkOut] = Field(default_factory=list)
    pdf_layers: list[dict[str, Any]] = Field(default_factory=list)
    cut_layer_config: dict[str, Any] = Field(default_factory=dict)
    plt_profile: dict[str, Any] = Field(default_factory=dict)
    clean_pdf_path: str | None = None
    warnings: list[str] = Field(default_factory=list)
