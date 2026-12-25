"""
Cấu hình trung tâm cho Python Graphics Engine (`python-engine`).

Mọi giá trị đều đọc từ biến môi trường (hoặc file `python-engine/.env` nếu có)
để đồng bộ trực tiếp với Laravel (`IMPOSITION_ENGINE_TOKEN`) và dễ test bằng monkeypatch.
"""

from __future__ import annotations

import os
from dataclasses import dataclass
from pathlib import Path

from dotenv import load_dotenv

ENGINE_ROOT = Path(__file__).resolve().parents[1]
REPO_ROOT = ENGINE_ROOT.parent
DEFAULT_STORAGE_DIR = REPO_ROOT / "storage" / "app" / "imposition"

# Nạp .env cục bộ trong python-engine trước, fallback về .env gốc của Laravel (không ghi đè env hệ thống / Supervisor).
load_dotenv(ENGINE_ROOT / ".env", override=False)
load_dotenv(REPO_ROOT / ".env", override=False)


@dataclass(frozen=True)
class EngineSettings:
    host: str
    port: int
    internal_token: str
    allowed_base_dir: Path
    max_image_pixels: int
    max_sheet_mm: float
    log_level: str


def get_settings() -> EngineSettings:
    """Trả về snapshot cấu hình hiện hành từ biến môi trường."""
    raw_base_dir = os.getenv("IMPOSITION_ALLOWED_BASE_DIR", "").strip()
    base_dir = Path(raw_base_dir) if raw_base_dir else DEFAULT_STORAGE_DIR
    resolved_base = Path(os.path.realpath(base_dir))

    return EngineSettings(
        host=os.getenv("IMPOSITION_ENGINE_HOST", "127.0.0.1").strip() or "127.0.0.1",
        port=int(os.getenv("IMPOSITION_ENGINE_PORT", "8001")),
        internal_token=os.getenv("IMPOSITION_ENGINE_TOKEN", "").strip(),
        allowed_base_dir=resolved_base,
        max_image_pixels=int(os.getenv("IMPOSITION_MAX_IMAGE_PIXELS", "80000000")),
        max_sheet_mm=float(os.getenv("IMPOSITION_MAX_SHEET_MM", "2000")),
        log_level=os.getenv("IMPOSITION_LOG_LEVEL", "INFO").upper(),
    )
