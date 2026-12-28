"""Pydantic schemas cho feature Visual Styles (`/api/visual-styles/*`)."""

from __future__ import annotations

from pydantic import BaseModel, Field


class CropRectIn(BaseModel):
    """Vùng crop chuẩn hóa theo tỷ lệ 0..1 trên ảnh gốc đã xoay EXIF."""

    x: float = Field(ge=0.0, le=1.0, default=0.0)
    y: float = Field(ge=0.0, le=1.0, default=0.0)
    width: float = Field(gt=0.0, le=1.0, default=1.0)
    height: float = Field(gt=0.0, le=1.0, default=1.0)


class AnalyzeVisualImageRequest(BaseModel):
    """Hỗ trợ truyền `image_base64` hoặc `file_path` (đã khóa path-jail)."""

    image_base64: str | None = Field(default=None, description="Ảnh mã hóa base64 (có thể kèm data URL prefix).")
    file_path: str | None = Field(default=None, description="Đường dẫn file nằm trong ALLOWED_BASE_DIRS.")
    crop_rect: CropRectIn | None = Field(default=None, description="Vùng thiết kế cần crop trước khi đo màu.")
    palette_size: int = Field(default=6, ge=2, le=10, description="Số màu tối đa trích xuất từ K-Means Lab.")


class PaletteSwatchOut(BaseModel):
    hex: str
    rgb: list[int]
    ratio: float


class AnalyzeVisualImageResponse(BaseModel):
    width: int
    height: int
    cropped_width: int
    cropped_height: int
    aspect_ratio: float
    has_transparency: bool
    opaque_ratio: float
    brightness: float
    saturation: float
    edge_density: float
    palette: list[PaletteSwatchOut]
    sha256: str
    phash: str
    dhash: str
    elapsed_ms: float


class HashCandidateIn(BaseModel):
    id: int | str
    sha256: str | None = None
    phash: str | None = None
    dhash: str | None = None


class DuplicateCheckRequest(BaseModel):
    sha256: str | None = None
    phash: str | None = None
    dhash: str | None = None
    candidates: list[HashCandidateIn] = Field(default_factory=list)
    max_hamming_distance: int = Field(default=8, ge=0, le=32)


class DuplicateMatchOut(BaseModel):
    id: int | str
    match_type: str  # exact_sha256 | near_hash
    phash_distance: int | None = None
    dhash_distance: int | None = None
    similarity: float


class DuplicateCheckResponse(BaseModel):
    exact_duplicates: list[DuplicateMatchOut]
    near_duplicates: list[DuplicateMatchOut]
    elapsed_ms: float
