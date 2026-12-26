"""Base strategy tách nền (re-export từ `base.py` để khớp cấu trúc thư mục plan)."""

from app.features.imposition.services.background import BackgroundRemoverStrategy

__all__ = ["BackgroundRemoverStrategy"]
