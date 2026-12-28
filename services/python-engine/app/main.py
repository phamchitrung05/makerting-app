"""
Điểm khởi chạy FastAPI cho Python Engine (`services/python-engine`).

- Chỉ lắng nghe nội bộ tại `127.0.0.1:8001` (không public Internet).
- Mọi API nghiệp vụ đều đi qua `InternalTokenMiddleware` (`X-Internal-Token`) và `resolve_safe_path`.
- Mỗi app con Python được gắn độc lập qua `APIRouter` với prefix `/api/<feature>`.
"""

from __future__ import annotations

import os

# Khóa số luồng OpenMP/BLAS/OpenCV về 1 trên mỗi worker Uvicorn để tránh tranh chấp CPU trên VPS 1–2 vCPU
os.environ.setdefault("OMP_NUM_THREADS", "1")
os.environ.setdefault("OPENBLAS_NUM_THREADS", "1")
os.environ.setdefault("MKL_NUM_THREADS", "1")
os.environ.setdefault("NUMEXPR_NUM_THREADS", "1")

from contextlib import asynccontextmanager

import cv2
from fastapi import FastAPI

cv2.setNumThreads(1)

from app import __version__
from app.core.config import get_settings
from app.core.health import router as health_router
from app.core.security import InternalTokenMiddleware
from app.features.imposition.router import router as imposition_router
from app.features.learning.router import router as learning_router
from app.features.visual_styles.router import router as visual_styles_router


@asynccontextmanager
async def lifespan(_app: FastAPI):
    settings = get_settings()
    for allowed_dir in settings.allowed_base_dirs:
        allowed_dir.mkdir(parents=True, exist_ok=True)
    yield


def create_app() -> FastAPI:
    app = FastAPI(
        title="Malibu Print Python Engine",
        version=__version__,
        docs_url=None,
        redoc_url=None,
        openapi_url=None,
        lifespan=lifespan,
    )

    app.add_middleware(InternalTokenMiddleware)

    # Core endpoints: GET /health, POST /internal/verify-path
    app.include_router(health_router)

    # Feature routers (chuẩn đa app: /api/<feature>/*)
    app.include_router(imposition_router, prefix="/api/imposition")
    app.include_router(learning_router, prefix="/api/learning")
    app.include_router(visual_styles_router, prefix="/api/visual-styles")

    # Tương thích ngược các đường dẫn gốc cũ (/layout/calculate, /presets/inspect, /items/analyze, /exports/generate)
    app.include_router(imposition_router, include_in_schema=False)

    return app


app = create_app()
