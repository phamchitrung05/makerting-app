"""
Thuật toán phân tích ảnh nhẹ cho Visual Styles V2 (chỉ dùng numpy, OpenCV, Pillow, scikit-learn):
- Chuẩn hóa hướng EXIF & cắt vùng `crop_rect` chuẩn hóa 0..1.
- Xử lý nền trong suốt PNG (loại pixel alpha thấp khỏi bảng màu & thống kê sáng/bão hòa).
- Trích bảng màu thật kèm tỷ lệ % diện tích bằng K-Means trên không gian màu CIE Lab.
- Đo độ sáng, độ bão hòa, mật độ cạnh (Canny) và tỷ lệ khung hình.
- Tính SHA-256, pHash (64-bit DCT) và dHash (64-bit gradient) phát hiện ảnh trùng / gần trùng.
"""

from __future__ import annotations

import base64
import hashlib
import io
import time

import cv2
import numpy as np
from PIL import Image, ImageOps
from sklearn.cluster import KMeans

from app.features.visual_styles.schemas import (
    AnalyzeVisualImageResponse,
    CropRectIn,
    DuplicateMatchOut,
    HashCandidateIn,
    PaletteSwatchOut,
)

# Giới hạn kích thước mẫu tính K-Means để giữ thời gian < 50ms và RAM thấp trên VPS nhỏ
_MAX_ANALYSIS_SIDE = 384
_MAX_KMEANS_PIXELS = 12000


def decode_base64_image(raw_b64: str) -> bytes:
    cleaned = raw_b64.strip()
    if "," in cleaned and cleaned.lower().startswith("data:"):
        cleaned = cleaned.split(",", 1)[1]
    return base64.b64decode(cleaned)


def _crop_rgba(rgba: np.ndarray, crop: CropRectIn | None) -> np.ndarray:
    if crop is None:
        return rgba

    h, w = rgba.shape[:2]
    x0 = max(0, min(w - 1, int(round(crop.x * w))))
    y0 = max(0, min(h - 1, int(round(crop.y * h))))
    cw = max(1, int(round(crop.width * w)))
    ch = max(1, int(round(crop.height * h)))
    x1 = min(w, x0 + cw)
    y1 = min(h, y0 + ch)

    if x1 <= x0 or y1 <= y0:
        return rgba

    return rgba[y0:y1, x0:x1]


def _compute_phash(gray: np.ndarray) -> str:
    """64-bit perceptual hash từ khối tần số thấp 8×8 của DCT trên ảnh 32×32."""
    resized = cv2.resize(gray, (32, 32), interpolation=cv2.INTER_AREA)
    dct = cv2.dct(np.float32(resized))
    low = dct[:8, :8]
    # Bỏ thành phần DC (0,0) khi tính median để bền vững với độ sáng lệch
    flat = low.flatten()[1:]
    median = float(np.median(flat))
    bits = (low.flatten() > median).astype(np.uint8)
    value = 0
    for bit in bits:
        value = (value << 1) | int(bit)
    return f"{value:016x}"


def _compute_dhash(gray: np.ndarray) -> str:
    """64-bit difference hash so sánh gradient ngang trên ảnh 9×8."""
    resized = cv2.resize(gray, (9, 8), interpolation=cv2.INTER_AREA)
    diff = resized[:, 1:] > resized[:, :-1]
    value = 0
    for bit in diff.flatten():
        value = (value << 1) | (1 if bool(bit) else 0)
    return f"{value:016x}"


def _extract_palette_lab(rgb_pixels: np.ndarray, palette_size: int) -> list[PaletteSwatchOut]:
    if rgb_pixels.size == 0:
        return []

    n_pixels = rgb_pixels.shape[0]
    if n_pixels > _MAX_KMEANS_PIXELS:
        step = max(1, n_pixels // _MAX_KMEANS_PIXELS)
        sampled = rgb_pixels[::step][:_MAX_KMEANS_PIXELS]
    else:
        sampled = rgb_pixels

    # Tìm số cụm thực tế không vượt quá số màu duy nhất trong ảnh
    unique_count = int(np.unique(sampled, axis=0).shape[0])
    k = max(1, min(int(palette_size), unique_count, sampled.shape[0]))

    if k == 1:
        mean_rgb = np.clip(np.round(sampled.mean(axis=0)), 0, 255).astype(int)
        r, g, b = int(mean_rgb[0]), int(mean_rgb[1]), int(mean_rgb[2])
        return [PaletteSwatchOut(hex=f"#{r:02X}{g:02X}{b:02X}", rgb=[r, g, b], ratio=1.0)]

    lab_pixels = cv2.cvtColor(sampled.reshape(-1, 1, 3), cv2.COLOR_RGB2LAB).reshape(-1, 3).astype(np.float32)

    km = KMeans(n_clusters=k, n_init=4, max_iter=60, random_state=42)
    labels = km.fit_predict(lab_pixels)
    centers_lab = np.clip(np.round(km.cluster_centers_), 0, 255).astype(np.uint8)
    centers_rgb = cv2.cvtColor(centers_lab.reshape(-1, 1, 3), cv2.COLOR_LAB2RGB).reshape(-1, 3)

    counts = np.bincount(labels, minlength=k)
    total = float(counts.sum()) or 1.0

    order = np.argsort(-counts)
    swatches: list[PaletteSwatchOut] = []
    for idx in order:
        ratio = round(float(counts[idx]) / total, 4)
        if ratio <= 0.0:
            continue
        r, g, b = int(centers_rgb[idx][0]), int(centers_rgb[idx][1]), int(centers_rgb[idx][2])
        swatches.append(PaletteSwatchOut(hex=f"#{r:02X}{g:02X}{b:02X}", rgb=[r, g, b], ratio=ratio))

    return swatches


def analyze_image_bytes(
    image_bytes: bytes,
    *,
    crop_rect: CropRectIn | None = None,
    palette_size: int = 6,
) -> AnalyzeVisualImageResponse:
    """Phân tích đầy đủ ảnh tham chiếu từ raw bytes."""
    t0 = time.perf_counter()
    sha256 = hashlib.sha256(image_bytes).hexdigest()

    with Image.open(io.BytesIO(image_bytes)) as img:
        oriented = ImageOps.exif_transpose(img).convert("RGBA")
        orig_w, orig_h = oriented.size
        rgba_full = np.array(oriented)

    cropped = _crop_rgba(rgba_full, crop_rect)
    crop_h, crop_w = cropped.shape[:2]

    # Thu nhỏ ảnh phân tích để giữ latency thấp & RAM ổn định
    max_side = max(crop_h, crop_w)
    if max_side > _MAX_ANALYSIS_SIDE:
        scale = _MAX_ANALYSIS_SIDE / float(max_side)
        work_w = max(1, int(round(crop_w * scale)))
        work_h = max(1, int(round(crop_h * scale)))
        work = cv2.resize(cropped, (work_w, work_h), interpolation=cv2.INTER_AREA)
    else:
        work = cropped

    alpha = work[:, :, 3]
    opaque_mask = alpha >= 128
    total_pixels = float(alpha.size) or 1.0
    opaque_ratio = float(opaque_mask.sum()) / total_pixels
    has_transparency = opaque_ratio < 0.995

    rgb = work[:, :, :3]
    valid_rgb = rgb[opaque_mask] if opaque_mask.any() else rgb.reshape(-1, 3)

    # Bảng màu Lab K-Means trên đúng các pixel không trong suốt
    palette = _extract_palette_lab(valid_rgb, palette_size)

    # Thống kê sáng & bão hòa trên không gian HSV (chỉ pixel không trong suốt)
    hsv_valid = cv2.cvtColor(valid_rgb.reshape(-1, 1, 3), cv2.COLOR_RGB2HSV).reshape(-1, 3)
    brightness = round(float(hsv_valid[:, 2].mean()) / 255.0, 4) if hsv_valid.size else 0.0
    saturation = round(float(hsv_valid[:, 1].mean()) / 255.0, 4) if hsv_valid.size else 0.0

    # Chuẩn bị ảnh nền trắng cho grayscale / hash / edge density
    white_bg = np.full_like(rgb, 255, dtype=np.uint8)
    alpha_f = (alpha.astype(np.float32) / 255.0)[:, :, None]
    composited = np.clip(rgb * alpha_f + white_bg * (1.0 - alpha_f), 0, 255).astype(np.uint8)
    gray = cv2.cvtColor(composited, cv2.COLOR_RGB2GRAY)

    edges = cv2.Canny(gray, 100, 200)
    edge_density = round(float((edges > 0).sum()) / float(edges.size or 1), 4)

    phash = _compute_phash(gray)
    dhash = _compute_dhash(gray)

    elapsed_ms = round((time.perf_counter() - t0) * 1000.0, 2)
    aspect_ratio = round(float(crop_w) / float(crop_h or 1), 4)

    return AnalyzeVisualImageResponse(
        width=orig_w,
        height=orig_h,
        cropped_width=crop_w,
        cropped_height=crop_h,
        aspect_ratio=aspect_ratio,
        has_transparency=has_transparency,
        opaque_ratio=round(opaque_ratio, 4),
        brightness=brightness,
        saturation=saturation,
        edge_density=edge_density,
        palette=palette,
        sha256=sha256,
        phash=phash,
        dhash=dhash,
        elapsed_ms=elapsed_ms,
    )


def _hamming_hex(left: str | None, right: str | None) -> int | None:
    if not left or not right or len(left) != len(right):
        return None
    try:
        return (int(left, 16) ^ int(right, 16)).bit_count()
    except ValueError:
        return None


def check_duplicates(
    *,
    sha256: str | None,
    phash: str | None,
    dhash: str | None,
    candidates: list[HashCandidateIn],
    max_hamming_distance: int = 8,
) -> tuple[list[DuplicateMatchOut], list[DuplicateMatchOut], float]:
    t0 = time.perf_counter()
    exact: list[DuplicateMatchOut] = []
    near: list[DuplicateMatchOut] = []

    for cand in candidates:
        if sha256 and cand.sha256 and sha256.lower() == cand.sha256.lower():
            exact.append(
                DuplicateMatchOut(
                    id=cand.id,
                    match_type="exact_sha256",
                    phash_distance=0,
                    dhash_distance=0,
                    similarity=1.0,
                )
            )
            continue

        p_dist = _hamming_hex(phash, cand.phash)
        d_dist = _hamming_hex(dhash, cand.dhash)
        dists = [d for d in (p_dist, d_dist) if d is not None]
        if not dists:
            continue

        best = min(dists)
        if best <= max_hamming_distance:
            sim = round(max(0.0, 1.0 - (best / 64.0)), 4)
            near.append(
                DuplicateMatchOut(
                    id=cand.id,
                    match_type="near_hash",
                    phash_distance=p_dist,
                    dhash_distance=d_dist,
                    similarity=sim,
                )
            )

    near.sort(key=lambda m: -m.similarity)
    elapsed_ms = round((time.perf_counter() - t0) * 1000.0, 2)
    return exact, near, elapsed_ms
