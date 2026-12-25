"""
Lớp bảo mật nội bộ cho Python Graphics Engine:
1. Xác thực header `X-Internal-Token` bằng so sánh constant-time (`hmac.compare_digest`),
   chế độ fail-closed (nếu chưa cấu hình token -> trả 503).
2. Khóa đường dẫn (`realpath` Path-Jail): chỉ cho phép đọc/ghi file nằm hoàn toàn bên trong
   `ALLOWED_BASE_DIR` (`storage/app/imposition/`), chặn path traversal (`../../.env`),
   symlink trỏ ra ngoài, null byte và tấn công trùng tiền tố thư mục (`imposition-evil/`).
"""

from __future__ import annotations

import hmac
import os
from pathlib import Path

from fastapi import HTTPException, Request, status
from fastapi.responses import JSONResponse
from starlette.middleware.base import BaseHTTPMiddleware

from app.config import EngineSettings, get_settings

PUBLIC_PATHS = frozenset({"/health"})


class PathSecurityError(ValueError):
    """Ném ra khi đường dẫn vi phạm phạm vi path-jail hoặc chứa ký tự không hợp lệ."""


def resolve_safe_path(
    raw_path: str | os.PathLike[str],
    *,
    base_dir: Path | None = None,
    must_exist: bool = False,
    allow_base_dir: bool = False,
) -> Path:
    """
    Chuẩn hóa và xác minh đường dẫn nằm nghiêm ngặt bên trong `base_dir`.

    - Hỗ trợ truyền cả đường dẫn tương đối (so với `base_dir`) lẫn đường dẫn tuyệt đối.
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
    root_real = os.path.realpath(base_dir if base_dir is not None else settings.allowed_base_dir)

    candidate = Path(path_str)
    if not candidate.is_absolute():
        candidate = Path(root_real) / candidate

    target_real = os.path.realpath(candidate)

    try:
        common = os.path.commonpath([root_real, target_real])
    except ValueError as exc:
        # Khác ổ đĩa trên Windows (vd C:\ vs E:\)
        raise PathSecurityError("Đường dẫn nằm ngoài ổ đĩa / thư mục được cấp phép.") from exc

    if os.path.normcase(common) != os.path.normcase(root_real):
        raise PathSecurityError("Đường dẫn vi phạm path-jail (nằm ngoài thư mục lưu trữ được cấp phép).")

    if not allow_base_dir and os.path.normcase(target_real) == os.path.normcase(root_real):
        raise PathSecurityError("Không được trỏ trực tiếp vào thư mục gốc path-jail.")

    resolved = Path(target_real)
    if must_exist and not resolved.exists():
        raise FileNotFoundError(f"Không tìm thấy tệp trong phạm vi được cấp phép: {resolved.name}")

    return resolved


def verify_internal_token(provided_token: str | None, settings: EngineSettings | None = None) -> None:
    """Xác thực `X-Internal-Token` ở chế độ fail-closed."""
    cfg = settings or get_settings()

    if not cfg.internal_token:
        raise HTTPException(
            status_code=status.HTTP_503_SERVICE_UNAVAILABLE,
            detail="IMPOSITION_ENGINE_TOKEN chưa được cấu hình trên máy chủ Engine.",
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
