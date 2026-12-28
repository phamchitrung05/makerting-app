"""APIRouter cho feature Visual Styles (`/api/visual-styles/*`)."""

from __future__ import annotations

from fastapi import APIRouter, HTTPException, status

from app.core.security import PathSecurityError, resolve_safe_path
from app.features.visual_styles.schemas import (
    AnalyzeVisualImageRequest,
    AnalyzeVisualImageResponse,
    DuplicateCheckRequest,
    DuplicateCheckResponse,
)
from app.features.visual_styles.services.image_analyzer import (
    analyze_image_bytes,
    check_duplicates,
    decode_base64_image,
)

router = APIRouter(tags=["visual-styles"])


@router.post("/analyze-image", response_model=AnalyzeVisualImageResponse)
def analyze_visual_image(payload: AnalyzeVisualImageRequest) -> AnalyzeVisualImageResponse:
    """Chuẩn hóa EXIF, crop vùng nhãn, đo bảng màu Lab K-Means & tính pHash/dHash/SHA-256."""
    raw_bytes: bytes | None = None

    if payload.image_base64:
        try:
            raw_bytes = decode_base64_image(payload.image_base64)
        except Exception as exc:
            raise HTTPException(
                status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
                detail=f"Dữ liệu image_base64 không hợp lệ: {exc}",
            ) from exc
    elif payload.file_path:
        try:
            safe_path = resolve_safe_path(payload.file_path, must_exist=True)
            raw_bytes = safe_path.read_bytes()
        except PathSecurityError as exc:
            raise HTTPException(
                status_code=status.HTTP_403_FORBIDDEN,
                detail=str(exc),
            ) from exc
        except FileNotFoundError as exc:
            raise HTTPException(
                status_code=status.HTTP_404_NOT_FOUND,
                detail=str(exc),
            ) from exc
    else:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
            detail="Cần truyền image_base64 hoặc file_path.",
        )

    if not raw_bytes:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
            detail="Dữ liệu ảnh rỗng.",
        )

    try:
        return analyze_image_bytes(
            raw_bytes,
            crop_rect=payload.crop_rect,
            palette_size=payload.palette_size,
        )
    except Exception as exc:
        raise HTTPException(
            status_code=status.HTTP_422_UNPROCESSABLE_ENTITY,
            detail=f"Không thể phân tích ảnh: {exc}",
        ) from exc


@router.post("/check-duplicates", response_model=DuplicateCheckResponse)
def check_visual_duplicates(payload: DuplicateCheckRequest) -> DuplicateCheckResponse:
    """Đối chiếu SHA-256, pHash & dHash tìm ảnh trùng chính xác hoặc gần trùng."""
    exact, near, elapsed_ms = check_duplicates(
        sha256=payload.sha256,
        phash=payload.phash,
        dhash=payload.dhash,
        candidates=payload.candidates,
        max_hamming_distance=payload.max_hamming_distance,
    )
    return DuplicateCheckResponse(
        exact_duplicates=exact,
        near_duplicates=near,
        elapsed_ms=elapsed_ms,
    )
