"""
Tầng 2 tách nền AI (`ai_rembg.py`) — Lazy-load ONNX qua `rembg` với model thương mại an toàn.

Nguyên tắc an toàn hạ tầng:
- KHÔNG tự nạp model lúc khởi động FastAPI (giữ RAM VPS cơ bản ~100–150 MB).
- Chỉ kích hoạt khi cấu hình `IMPOSITION_ENABLE_AI_BG=true` và gói `rembg` + `onnxruntime` đã được cài.
- Chỉ cho phép danh sách model mã nguồn mở dùng thương mại an toàn:
  + `isnet-general-use` (Apache-2.0, nhanh CPU, tốt cho sản phẩm/logo/tem)
  + `birefnet-general-lite` (MIT, biên sắc nét cho tóc/bóng đổ)
  + `u2net` (Apache-2.0)
- Bảo toàn 100% pixel RGB ảnh gốc (chỉ lấy alpha matte từ AI + khử viền sáng `_defringe_edges`).
"""

from __future__ import annotations

import importlib.util
import threading
from typing import Any

import numpy as np
from PIL import Image

from app.core.config import EngineSettings
from app.features.imposition.services.background.base import BackgroundRemoverStrategy
from app.features.imposition.services.background.flood_fill import _defringe_edges

COMMERCIAL_SAFE_MODELS = {
    "isnet-general-use",
    "birefnet-general-lite",
    "u2net",
}

_SESSION_LOCK = threading.Lock()
_SESSION_CACHE: dict[str, Any] = {}


def is_ai_bg_installed() -> bool:
    """Kiểm tra `rembg` và `onnxruntime` có sẵn trong môi trường Python hay không."""
    return (
        importlib.util.find_spec("rembg") is not None
        and importlib.util.find_spec("onnxruntime") is not None
    )


def is_ai_bg_available(settings: EngineSettings) -> bool:
    """Trả `True` chỉ khi cấu hình bật `IMPOSITION_ENABLE_AI_BG=true` và thư viện đã cài đủ."""
    return bool(settings.enable_ai_bg) and is_ai_bg_installed()


def _get_or_create_session(model_name: str) -> Any:
    if model_name not in COMMERCIAL_SAFE_MODELS:
        allowed = ", ".join(sorted(COMMERCIAL_SAFE_MODELS))
        raise ValueError(f"Model tách nền AI `{model_name}` không nằm trong danh sách thương mại an toàn ({allowed}).")

    with _SESSION_LOCK:
        cached = _SESSION_CACHE.get(model_name)
        if cached is not None:
            return cached

        from rembg import new_session  # Lazy import để không tốn RAM khi chưa dùng

        session = new_session(model_name=model_name, providers=["CPUExecutionProvider"])
        _SESSION_CACHE[model_name] = session
        return session


class AiRembgRemover(BackgroundRemoverStrategy):
    """Bộ tách nền Tầng 2 dùng `rembg` (lazy-load CPU ONNX), bảo toàn RGB gốc + de-fringing."""

    def __init__(self, *, model_name: str = "isnet-general-use") -> None:
        self.model_name = model_name

    def remove(
        self,
        rgba: np.ndarray,
        *,
        tolerance: int = 15,
        remove_inner_holes: bool = False,
    ) -> np.ndarray:
        if rgba.ndim != 3 or rgba.shape[2] != 4:
            raise ValueError("Ảnh đầu vào phải có định dạng RGBA (H, W, 4).")

        if not is_ai_bg_installed():
            raise ValueError(
                "Tách nền AI chưa sẵn sàng: cần cài `python-engine/requirements-ai.txt` "
                "và bật `IMPOSITION_ENABLE_AI_BG=true`."
            )

        from rembg import remove as rembg_remove

        session = _get_or_create_session(self.model_name)
        pil_in = Image.fromarray(rgba[:, :, :3])
        # Chỉ lấy kênh mask mềm (only_mask=True) để giữ nguyên 100% pixel RGB gốc không bị suy hao
        mask_img = rembg_remove(pil_in, session=session, only_mask=True)
        ai_alpha = np.array(mask_img.convert("L"), dtype=np.uint8)

        # Kết hợp với kênh alpha gốc (vùng vốn đã trong suốt thì giữ nguyên trong suốt)
        orig_alpha = rgba[:, :, 3]
        combined_alpha = np.minimum(orig_alpha, ai_alpha)

        # Cho phép tinh chỉnh nhẹ độ gắt viền bóng đổ theo thanh `tolerance` (15 là mặc định trung tính)
        tol = max(0, min(80, int(tolerance)))
        if tol > 15:
            # Xóa mạnh hơn các quầng bóng mờ thấp (alpha < floor_cut)
            floor_cut = min(140, int((tol - 15) * 2.0))
            combined_alpha = np.where(combined_alpha < floor_cut, 0, combined_alpha).astype(np.uint8)

        result = rgba.copy()
        result[:, :, 3] = combined_alpha
        return _defringe_edges(result)
