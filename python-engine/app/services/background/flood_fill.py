"""
Tầng 1 tách nền — OpenCV Edge Flood-Fill + De-fringing + Auto-Trim (`flood_fill.py`).

Đặc tính kỹ thuật:
- Chỉ loang từ 4 biên ngoài vào bằng `cv2.floodFill` (cộng ngưỡng `tolerance`),
  bảo toàn 100% chi tiết trắng nằm bên trong hình (mắt, răng, áo trắng, chữ trắng).
- Công tắc tùy chọn `remove_inner_holes`: tách thêm lỗ sáng khép kín bên trong khi cần.
- Khử viền sáng (De-fringing) & làm mịn răng cưa biên alpha (Anti-aliasing) trước khi Auto-Trim.
- Không nén lại hay hạ DPI ảnh gốc; giữ nguyên 100% pixel vùng tem thật.
"""

from __future__ import annotations

import cv2
import numpy as np

from app.services.background.base import BackgroundRemoverStrategy


def _estimate_border_bg_color(rgb: np.ndarray, alpha: np.ndarray) -> np.ndarray:
    """Lấy màu nền đại diện dọc theo 4 biên ảnh (ưu tiên các pixel sáng/trắng hoặc đồng màu ở viền)."""
    top = rgb[0, alpha[0] > 200]
    bottom = rgb[-1, alpha[-1] > 200]
    left = rgb[:, 0][alpha[:, 0] > 200]
    right = rgb[:, -1][alpha[:, -1] > 200]

    samples = [arr for arr in (top, bottom, left, right) if arr.size > 0]
    if not samples:
        return np.array([255, 255, 255], dtype=np.float32)

    border_pixels = np.concatenate(samples, axis=0)
    return np.median(border_pixels, axis=0).astype(np.float32)


def _defringe_edges(rgba: np.ndarray) -> np.ndarray:
    """
    Khử viền sáng/trắng (de-fringing) tại dải biên bán trong suốt bằng cách thay RGB
    của các pixel viền mỏng bằng màu nội thất gần nhất (morphological dilation của vùng đục).
    """
    alpha = rgba[:, :, 3]
    semi_mask = (alpha > 0) & (alpha < 245)
    if not np.any(semi_mask):
        return rgba

    opaque_mask = (alpha >= 245).astype(np.uint8)
    if not np.any(opaque_mask):
        return rgba

    # Tìm pixel đục gần nhất bằng distanceTransform có nhãn (nhanh, chuẩn xác, không lem màu nền)
    inv_opaque = (1 - opaque_mask).astype(np.uint8)
    _, labels = cv2.distanceTransformWithLabels(
        inv_opaque,
        cv2.DIST_L2,
        3,
        labelType=cv2.DIST_LABEL_PIXEL,
    )
    opaque_coords = np.argwhere(opaque_mask > 0)
    if opaque_coords.size == 0:
        return rgba

    out = rgba.copy()
    ys, xs = np.where(semi_mask)
    nearest_ids = labels[ys, xs] - 1
    valid = (nearest_ids >= 0) & (nearest_ids < len(opaque_coords))
    if np.any(valid):
        src_coords = opaque_coords[nearest_ids[valid]]
        out[ys[valid], xs[valid], :3] = rgba[src_coords[:, 0], src_coords[:, 1], :3]

    return out


class EdgeFloodFillRemover(BackgroundRemoverStrategy):
    """Bộ tách nền Tầng 1: OpenCV Edge Flood-Fill siêu nhẹ RAM, bảo toàn chi tiết trắng bên trong."""

    def remove(
        self,
        rgba: np.ndarray,
        *,
        tolerance: int = 15,
        remove_inner_holes: bool = False,
    ) -> np.ndarray:
        if rgba.ndim != 3 or rgba.shape[2] != 4:
            raise ValueError("Ảnh đầu vào phải có định dạng RGBA (H, W, 4).")

        h, w = rgba.shape[:2]
        tol = max(0, min(80, int(tolerance)))
        rgb = rgba[:, :, :3]
        orig_alpha = rgba[:, :, 3].copy()

        # Kiểm tra xem ảnh đã có sẵn nền trong suốt quanh 4 biên chưa
        border_alpha = np.concatenate([orig_alpha[0, :], orig_alpha[-1, :], orig_alpha[:, 0], orig_alpha[:, -1]])
        already_transparent = float(np.mean(border_alpha < 30)) > 0.50

        if already_transparent and not remove_inner_holes:
            return rgba.copy()

        # Đệm 1 pixel nền xung quanh để 4 biên thông nhau trong 1 lần floodFill duy nhất
        bg_color = _estimate_border_bg_color(rgb, orig_alpha)
        pad_color = tuple(int(round(c)) for c in bg_color)

        padded_rgb = cv2.copyMakeBorder(
            rgb,
            1,
            1,
            1,
            1,
            borderType=cv2.BORDER_CONSTANT,
            value=pad_color,
        )

        # Với ảnh có alpha sẵn, tô các pixel đã trong suốt bằng màu nền để floodFill đi xuyên mượt
        if np.any(orig_alpha < 30):
            trans_y, trans_x = np.where(orig_alpha < 30)
            padded_rgb[trans_y + 1, trans_x + 1] = pad_color

        ff_mask = np.zeros((h + 4, w + 4), dtype=np.uint8)
        diff = (tol, tol, tol)
        flags = (
            4
            | (255 << 8)
            | cv2.FLOODFILL_MASK_ONLY
            | cv2.FLOODFILL_FIXED_RANGE
        )
        cv2.floodFill(padded_rgb, ff_mask, (0, 0), 0, diff, diff, flags)

        # Cắt bỏ lớp đệm (1px padding ảnh + 1px padding mask của OpenCV = 2px mỗi cạnh)
        bg_mask = ff_mask[2 : h + 2, 2 : w + 2] > 0

        if remove_inner_holes:
            # Tách thêm các vùng khép kín có màu gần trùng nền biên (và thuộc nhóm sáng)
            color_dist = np.max(np.abs(rgb.astype(np.int16) - bg_color.astype(np.int16)), axis=2)
            inner_holes = (color_dist <= tol) & (~bg_mask) & (orig_alpha > 30)
            bg_mask = bg_mask | inner_holes

        new_alpha = orig_alpha.copy()
        new_alpha[bg_mask] = 0

        # Anti-aliasing nhẹ ở đúng vùng biên tiếp giáp giữa nền mới tách và vật thể
        fg_binary = (new_alpha > 127).astype(np.uint8) * 255
        kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (3, 3))
        dilated = cv2.dilate(fg_binary, kernel, iterations=1)
        eroded = cv2.erode(fg_binary, kernel, iterations=1)
        edge_band = (dilated > 0) & (eroded == 0)

        if np.any(edge_band):
            soft_alpha = cv2.GaussianBlur(new_alpha, (3, 3), 0.7)
            new_alpha[edge_band] = soft_alpha[edge_band]

        result = rgba.copy()
        result[:, :, 3] = new_alpha
        return _defringe_edges(result)


def auto_trim_rgba(rgba: np.ndarray, alpha_threshold: int = 12) -> tuple[np.ndarray, tuple[int, int, int, int]]:
    """
    Lọc bỏ đốm nhiễu cô lập siêu nhỏ (< 16 px và < 0.1% diện tích thành phần chính)
    rồi cắt sát hộp bao thật của vật thể (loại bỏ khoảng trống trong suốt xung quanh).
    Trả về `(trimmed_rgba, (x0, y0, x1, y1))`.
    """
    cleaned = rgba.copy()
    alpha = cleaned[:, :, 3]
    binary = (alpha > alpha_threshold).astype(np.uint8)
    num_labels, labels, stats, _ = cv2.connectedComponentsWithStats(binary, connectivity=8)

    if num_labels > 2:
        areas = stats[1:, cv2.CC_STAT_AREA]
        max_area = int(areas.max()) if areas.size > 0 else 0
        min_keep = min(max(16, int(max_area * 0.001)), max_area)
        for label_id in range(1, num_labels):
            if int(stats[label_id, cv2.CC_STAT_AREA]) < min_keep:
                cleaned[labels == label_id, 3] = 0

    ys, xs = np.where(cleaned[:, :, 3] > alpha_threshold)
    if ys.size == 0 or xs.size == 0:
        h, w = cleaned.shape[:2]
        return cleaned, (0, 0, w, h)

    x0, x1 = int(xs.min()), int(xs.max()) + 1
    y0, y1 = int(ys.min()), int(ys.max()) + 1
    return cleaned[y0:y1, x0:x1].copy(), (x0, y0, x1, y1)
