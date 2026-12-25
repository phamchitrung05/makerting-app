"""
Điểm khởi chạy FastAPI cho Python Graphics Engine (`python-engine`).

Chỉ lắng nghe nội bộ tại `127.0.0.1:8001` (không public Internet), mọi API nghiệp vụ
đều đi qua `InternalTokenMiddleware` (`X-Internal-Token`) và `resolve_safe_path`.
"""

from __future__ import annotations

import platform
from contextlib import asynccontextmanager

from fastapi import FastAPI, HTTPException, status

from app import __version__
from app.config import get_settings
from app.schemas.common import HealthResponse, PathCheckRequest, PathCheckResponse
from app.schemas.export import ExportGenerateRequest, ExportGenerateResponse
from app.schemas.item import ItemAnalyzeRequest, ItemAnalyzeResponse
from app.schemas.layout import LayoutCalculateRequest, LayoutCalculateResponse
from app.schemas.preset import PresetInspectRequest, PresetInspectResponse
from app.security import InternalTokenMiddleware, PathSecurityError, resolve_safe_path
from app.services.export.exporter import generate_production_exports
from app.services.export.preset_inspector import inspect_preset_files
from app.services.items.analyzer import analyze_item_image
from app.services.nesting.calculator import calculate_layout


@asynccontextmanager
async def lifespan(_app: FastAPI):
    settings = get_settings()
    settings.allowed_base_dir.mkdir(parents=True, exist_ok=True)
    yield


def create_app() -> FastAPI:
    app = FastAPI(
        title="Malibu Print Imposition Engine",
        version=__version__,
        docs_url=None,
        redoc_url=None,
        openapi_url=None,
        lifespan=lifespan,
    )

    app.add_middleware(InternalTokenMiddleware)

    @app.get("/health", response_model=HealthResponse, tags=["system"])
    def health_check() -> HealthResponse:
        settings = get_settings()
        return HealthResponse(
            status="ok",
            version=__version__,
            python_version=platform.python_version(),
            storage_ready=settings.allowed_base_dir.exists(),
            token_configured=bool(settings.internal_token),
        )

    @app.post("/internal/verify-path", response_model=PathCheckResponse, tags=["security"])
    def verify_path(payload: PathCheckRequest) -> PathCheckResponse:
        settings = get_settings()
        try:
            resolved = resolve_safe_path(payload.path, must_exist=payload.must_exist)
        except PathSecurityError as exc:
            raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
        except FileNotFoundError as exc:
            raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc

        rel = resolved.relative_to(settings.allowed_base_dir).as_posix()
        return PathCheckResponse(
            ok=True,
            relative_path=rel,
            exists=resolved.exists(),
        )

    @app.post("/layout/calculate", response_model=LayoutCalculateResponse, tags=["layout"])
    def layout_calculate(payload: LayoutCalculateRequest) -> LayoutCalculateResponse:
        return calculate_layout(payload)

    @app.post("/presets/inspect", response_model=PresetInspectResponse, tags=["presets"])
    def presets_inspect(payload: PresetInspectRequest) -> PresetInspectResponse:
        try:
            return inspect_preset_files(payload)
        except PathSecurityError as exc:
            raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
        except FileNotFoundError as exc:
            raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc

    @app.post("/items/analyze", response_model=ItemAnalyzeResponse, tags=["items"])
    def items_analyze(payload: ItemAnalyzeRequest) -> ItemAnalyzeResponse:
        try:
            return analyze_item_image(payload)
        except PathSecurityError as exc:
            raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
        except FileNotFoundError as exc:
            raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc

    @app.post("/exports/generate", response_model=ExportGenerateResponse, tags=["exports"])
    def exports_generate(payload: ExportGenerateRequest) -> ExportGenerateResponse:
        try:
            return generate_production_exports(payload)
        except PathSecurityError as exc:
            raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
        except FileNotFoundError as exc:
            raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc
        except ValueError as exc:
            raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc

    return app


app = create_app()
