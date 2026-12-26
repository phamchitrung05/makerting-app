"""
Cấu hình trung tâm cho Python Engine (`services/python-engine`).

Ưu tiên đọc bộ biến chuẩn `PYTHON_ENGINE_*` và tự động fallback sang biến cũ
`IMPOSITION_ENGINE_*` / `IMPOSITION_ALLOWED_BASE_DIR` để tương thích ngược tuyệt đối.
Hỗ trợ nhiều thư mục path-jail (`PYTHON_ENGINE_ALLOWED_BASE_DIRS`) phân tách bằng `,` hoặc `;`
để các feature khác nhau dùng chung 1 Python Engine an toàn.
"""

from __future__ import annotations

import os
import re
from dataclasses import dataclass
from pathlib import Path

from dotenv import load_dotenv

# services/python-engine/app/core/config.py -> parents[2] = services/python-engine, parents[4] = repo root
ENGINE_ROOT = Path(__file__).resolve().parents[2]
REPO_ROOT = Path(__file__).resolve().parents[4]
DEFAULT_STORAGE_DIR = REPO_ROOT / "storage" / "app" / "imposition"

# Nạp .env cục bộ trong services/python-engine trước, fallback về .env gốc của Laravel (không ghi đè env hệ thống / Supervisor).
load_dotenv(ENGINE_ROOT / ".env", override=False)
load_dotenv(REPO_ROOT / ".env", override=False)


@dataclass(frozen=True)
class EngineSettings:
    host: str
    port: int
    internal_token: str
    allowed_base_dirs: tuple[Path, ...]
    max_image_pixels: int
    max_sheet_mm: float
    log_level: str
    enable_ai_bg: bool = False
    ai_bg_model: str = "isnet-general-use"

    @property
    def allowed_base_dir(self) -> Path:
        """Thư mục gốc mặc định (phần tử đầu tiên trong `allowed_base_dirs`)."""
        return self.allowed_base_dirs[0]


def _get_env(*names: str, default: str = "") -> str:
    """Đọc biến môi trường theo thứ tự ưu tiên; trả biến đầu tiên có giá trị (hoặc tồn tại nếu là rỗng tường minh)."""
    for name in names:
        if name in os.environ:
            val = os.environ[name].strip()
            if val != "":
                return val
    return default


def _get_token_env() -> str:
    """
    Đọc token xác thực theo thứ tự ưu tiên `PYTHON_ENGINE_TOKEN` -> `IMPOSITION_ENGINE_TOKEN`.
    Nếu biến ưu tiên được set tường minh là chuỗi rỗng (vd trong test fail-closed) thì tôn trọng giá trị rỗng đó.
    """
    if "PYTHON_ENGINE_TOKEN" in os.environ:
        return os.environ["PYTHON_ENGINE_TOKEN"].strip()
    if "IMPOSITION_ENGINE_TOKEN" in os.environ:
        return os.environ["IMPOSITION_ENGINE_TOKEN"].strip()
    return ""


def _parse_bool_env(*names: str, default: bool = False) -> bool:
    raw = _get_env(*names, default="").lower()
    if not raw:
        return default
    return raw in {"1", "true", "yes", "on"}


def _parse_allowed_base_dirs() -> tuple[Path, ...]:
    raw_multi = os.getenv("PYTHON_ENGINE_ALLOWED_BASE_DIRS", "").strip()
    raw_single = os.getenv("IMPOSITION_ALLOWED_BASE_DIR", "").strip()

    raw_items: list[str] = []
    if raw_multi:
        raw_items.extend(part.strip() for part in re.split(r"[,;]", raw_multi) if part.strip())
    if raw_single:
        raw_items.append(raw_single)

    if not raw_items:
        raw_items = [str(DEFAULT_STORAGE_DIR)]

    resolved: list[Path] = []
    seen: set[str] = set()
    for item in raw_items:
        p = Path(os.path.realpath(Path(item)))
        key = os.path.normcase(str(p))
        if key not in seen:
            seen.add(key)
            resolved.append(p)

    return tuple(resolved)


def get_settings() -> EngineSettings:
    """Trả về snapshot cấu hình hiện hành từ biến môi trường."""
    return EngineSettings(
        host=_get_env("PYTHON_ENGINE_HOST", "IMPOSITION_ENGINE_HOST", default="127.0.0.1"),
        port=int(_get_env("PYTHON_ENGINE_PORT", "IMPOSITION_ENGINE_PORT", default="8001")),
        internal_token=_get_token_env(),
        allowed_base_dirs=_parse_allowed_base_dirs(),
        max_image_pixels=int(_get_env("PYTHON_ENGINE_MAX_IMAGE_PIXELS", "IMPOSITION_MAX_IMAGE_PIXELS", default="80000000")),
        max_sheet_mm=float(_get_env("IMPOSITION_MAX_SHEET_MM", default="2000")),
        log_level=_get_env("PYTHON_ENGINE_LOG_LEVEL", "IMPOSITION_LOG_LEVEL", default="INFO").upper(),
        enable_ai_bg=_parse_bool_env("IMPOSITION_ENABLE_AI_BG", default=False),
        ai_bg_model=_get_env("IMPOSITION_AI_BG_MODEL", default="isnet-general-use"),
    )
