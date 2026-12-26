"""Router & schemas dùng chung cho health check (`GET /health`) và xác minh path-jail."""

from __future__ import annotations

import platform

from fastapi import APIRouter, HTTPException, status
from pydantic import BaseModel, Field

from app import __version__
from app.core.config import get_settings
from app.core.security import PathSecurityError, relative_to_allowed_dir, resolve_safe_path
from app.features.imposition.services.background.ai_rembg import is_ai_bg_available


class HealthResponse(BaseModel):
    status: str = "ok"
    service: str = "malibu-python-engine"
    version: str
    python_version: str
    features: list[str] = Field(default_factory=lambda: ["imposition"])
    storage_ready: bool
    token_configured: bool
    ai_bg_enabled: bool = False
    ai_bg_available: bool = False
    ai_bg_model: str = "isnet-general-use"


class PathCheckRequest(BaseModel):
    path: str = Field(..., min_length=1, description="Đường dẫn cần xác minh trong path-jail.")
    must_exist: bool = Field(default=False, description="Bắt buộc tệp phải tồn tại sẵn.")


class PathCheckResponse(BaseModel):
    ok: bool = True
    relative_path: str
    exists: bool


router = APIRouter(tags=["system"])


@router.get("/health", response_model=HealthResponse)
def health_check() -> HealthResponse:
    settings = get_settings()
    return HealthResponse(
        status="ok",
        version=__version__,
        python_version=platform.python_version(),
        features=["imposition"],
        storage_ready=all(d.exists() for d in settings.allowed_base_dirs),
        token_configured=bool(settings.internal_token),
        ai_bg_enabled=settings.enable_ai_bg,
        ai_bg_available=is_ai_bg_available(settings),
        ai_bg_model=settings.ai_bg_model,
    )


@router.post("/internal/verify-path", response_model=PathCheckResponse, tags=["security"])
def verify_path(payload: PathCheckRequest) -> PathCheckResponse:
    settings = get_settings()
    try:
        resolved = resolve_safe_path(payload.path, must_exist=payload.must_exist)
    except PathSecurityError as exc:
        raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
    except FileNotFoundError as exc:
        raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc

    return PathCheckResponse(
        ok=True,
        relative_path=relative_to_allowed_dir(resolved, settings),
        exists=resolved.exists(),
    )
