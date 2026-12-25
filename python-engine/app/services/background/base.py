"""Base strategy tách nền (re-export từ `base.py` để khớp cấu trúc thư mục plan)."""

from app.services.background import BackgroundRemoverStrategy

__all__ = ["BackgroundRemoverStrategy"]
