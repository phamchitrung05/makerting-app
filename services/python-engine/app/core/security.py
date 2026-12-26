"""
Lớp bảo mật nội bộ dùng chung cho Python Engine (`services/python-engine`):
1. Xác thực header `X-Internal-Token` bằng so sánh constant-time (`hmac.compare_digest`),
   chế độ fail-closed (nếu chưa cấu hình token -> trả 503).
2. Khóa đường dẫn (`realpath` Path-Jail đa thư mục): chỉ cho phép đọc/ghi file nằm hoàn toàn
   bên trong danh sách `ALLOWED_BASE_DIRS` (mặc định `storage/app/imposition/`), chặn path traversal
   (`../../.env`), symlink trỏ ra ngoài, null byte và tấn công trùng tiền tố thư mục (`imposition-evil/`).
"""

from __future__ import annotations

import hmac
import os
from pathlib import Path

from fastapi import HTTPException, Request, status
from fastapi.responses import JSONResponse
from starlette.middleware.base import BaseHTTPMiddleware

from app.core.config import EngineSettings, get_settings

PUBLIC_PATHS = frozenset({"/health"})


class PathSecurityError(ValueError):
    """Ném ra khi đường dẫn vi phạm phạm vi path-jail hoặc chứa ký tự không hợp lệ."""


def _is_within_root(target_real: str, root_real: str, *, allow_base_dir: bool) -> bool:
    try:
        common = os.path.commonpath([root_real, target_real])
    except ValueError:
        return False

    if os.path.normcase(common) != os.path.normcase(root_real):
        return False

    if not allow_base_dir and os.path.normcase(target_real) == os.path.normcase(root_real):
        return False

    return True


def resolve_safe_path(
    raw_path: str | os.PathLike[str],
    *,
    base_dir: Path | None = None,
    must_exist: bool = False,
    allow_base_dir: bool = False,
) -> Path:
    """
    Chuẩn hóa và xác minh đường dẫn nằm nghiêm ngặt bên trong `base_dir`
    (hoặc bất kỳ thư mục nào thuộc `settings.allowed_base_dirs` nếu `base_dir=None`).

    - Đường dẫn tương đối sẽ được ghép vào `base_dir` (hoặc `settings.allowed_base_dir`).
    - Đường dẫn tuyệt đối được kiểm tra với toàn bộ `allowed_base_dirs` khi `base_dir=None`.
    - Giải quyết toàn bộ `..` và symlink bằng `os.path.realpath` rồi kiểm tra qua
      `os.path.commonpath` để chặn tuyệt đối path traversal trên cả Windows và Linux.
    """
    if raw_path is None:
        raise PathSecurityError("Đường dẫn không được để trống.")

    path_str = os.fspath(raw_path).strip()
    if not path_str:
        raise PathSecurityError("Đường dẫn không được để trống.")

    if "\x00" in path_str:
        raise PathSecurityError("Đường dẫn chứa ký tự null không hợp lệ.")

    settings = get_settings()
    allowed_roots = (
        [os.path.realpath(base_dir)]
        if base_dir is not None
        else [os.path.realpath(d) for d in settings.allowed_base_dirs]
    )

    candidate = Path(path_str)
    if not candidate.is_absolute():
        candidate = Path(allowed_roots[0]) / candidate

    target_real = os.path.realpath(candidate)

    matched = any(
        _is_within_root(target_real, root_real, allow_base_dir=allow_base_dir)
        for root_real in allowed_roots
    )

    if not matched:
        if any(os.path.normcase(target_real) == os.path.normcase(r) for r in allowed_roots) and not allow_base_dir:
            raise PathSecurityError("Không được trỏ trực tiếp vào thư mục gốc path-jail.")
        raise PathSecurityError("Đường dẫn vi phạm path-jail (nằm ngoài thư mục lưu trữ được cấp phép).")

    resolved = Path(target_real)
    if must_exist and not resolved.exists():
        raise FileNotFoundError(f"Không tìm thấy tệp trong phạm vi được cấp phép: {resolved.name}")

    return resolved


def relative_to_allowed_dir(resolved: Path, settings: EngineSettings | None = None) -> str:
    """Trả đường dẫn tương đối (POSIX) so với thư mục path-jail khớp với `resolved`."""
    cfg = settings or get_settings()
    target_real = os.path.realpath(resolved)

    for root in cfg.allowed_base_dirs:
        root_real = os.path.realpath(root)
        if _is_within_root(target_real, root_real, allow_base_dir=True):
            return Path(target_real).relative_to(Path(root_real)).as_posix()

    return resolved.as_posix()


def verify_internal_token(provided_token: str | None, settings: EngineSettings | None = None) -> None:
    """Xác thực `X-Internal-Token` ở chế độ fail-closed."""
    cfg = settings or get_settings()

    if not cfg.internal_token:
        raise HTTPException(
            status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
            detail="PYTHON_ENGINE_TOKEN chưa được cấu hình trên máy chủ Engine.",
        )

    if not provided_token or not hmac.compare_digest(provided_token.strip(), cfg.internal_token):
        raise HTTPException(
            status_code=status.HTTP_401_UNAUTHORIZED,
            detail="X-Internal-Token không hợp lệ hoặc bị thiếu.",
        )


class InternalTokenMiddleware(BaseHTTPMiddleware):
    """Middleware bắt buộc `X-Internal-Token` trên mọi route ngoài `/health`."""

    async def dispatch(self, request: Request, call_next):  # type: ignore[override]
        if request.url.path in PUBLIC_PATHS:
            return await call_next(request)

        try:
            verify_internal_token(request.headers.get("X-Internal-Token"))
        except HTTPException as exc:
            return JSONResponse(
                status_code=exc.status_code,
                content={"ok": False, "error": exc.detail},
            )

        return await call_next(request)
