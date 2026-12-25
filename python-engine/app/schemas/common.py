"""Schema dùng chung cho health check và kiểm tra bảo mật nội bộ."""

from __future__ import annotations

from pydantic import BaseModel, Field


class HealthResponse(BaseModel):
    status: str = "ok"
    service: str = "malibu-imposition-engine"
    version: str
    python_version: str
    storage_ready: bool
    token_configured: bool


class PathCheckRequest(BaseModel):
    path: str = Field(..., min_length=1, description="Đường dẫn cần xác minh trong path-jail.")
    must_exist: bool = Field(default=False, description="Bắt buộc tệp phải tồn tại sẵn.")


class PathCheckResponse(BaseModel):
    ok: bool = True
    relative_path: str
    exists: bool
