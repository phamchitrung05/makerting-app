"""
Kết xuất 2 bản ảnh PNG duyệt mẫu gọn nhẹ (`proof_renderer.py`):
1. Bản sạch (`client_preview.png`): hình tem đã tách nền đặt trên nền ô cờ/sáng nhẹ, KHÔNG đường dao,
   để khách hàng nhìn đúng thành phẩm thực tế sẽ nhận được.
2. Bản kỹ thuật (`tech_proof.png`): phủ đường bế vector màu hồng `#ec4899` chuẩn tọa độ `mm` +
   thanh thông số kích thước hình / thành phẩm / offset / DPI cho chế bản & khách duyệt viền.
"""

from __future__ import annotations

from pathlib import Path

import cv2
import numpy as np
from PIL import Image

from app.features.imposition.services.contour.bezier_fit import BezierSubpath
from app.features.imposition.services.contour.validator import sample_bezier_subpath


def _make_checkerboard(width: int, height: int, tile: int = 16) -> np.ndarray:
    yy, xx = np.indices((height, width))
    even = ((xx // tile) + (yy // tile)) % 2 == 0
    bg = np.empty((height, width, 3), dtype=np.uint8)
    bg[even] = (244, 246, 250)
    bg[~even] = (226, 232, 240)
    return bg


def _alpha_composite_on_bg(bg_rgb: np.ndarray, fg_rgba: np.ndarray, x0: int, y0: int) -> np.ndarray:
    out = bg_rgb.copy()
    fh, fw = fg_rgba.shape[:2]
    bh, bw = out.shape[:2]

    sx0 = max(0, -x0)
    sy0 = max(0, -y0)
    dx0 = max(0, x0)
    dy0 = max(0, y0)
    cw = min(fw - sx0, bw - dx0)
    ch = min(fh - sy0, bh - dy0)
    if cw <= 0 or ch <= 0:
        return out

    patch_fg = fg_rgba[sy0 : sy0 + ch, sx0 : sx0 + cw]
    patch_bg = out[dy0 : dy0 + ch, dx0 : dx0 + cw].astype(np.float32)
    alpha = patch_fg[:, :, 3:4].astype(np.float32) / 255.0
    blended = patch_fg[:, :, :3].astype(np.float32) * alpha + patch_bg * (1.0 - alpha)
    out[dy0 : dy0 + ch, dx0 : dx0 + cw] = np.clip(blended, 0, 255).astype(np.uint8)
    return out


def _prepare_canvas_geometry(
    artwork_w_mm: float,
    artwork_h_mm: float,
    cut_w_mm: float,
    cut_h_mm: float,
    contour_origin_x_mm: float,
    contour_origin_y_mm: float,
    *,
    max_content_px: int = 760,
    margin_px: int = 48,
    footer_px: int = 0,
) -> dict[str, float | int]:
    min_x = min(0.0, contour_origin_x_mm)
    min_y = min(0.0, contour_origin_y_mm)
    max_x = max(artwork_w_mm, contour_origin_x_mm + cut_w_mm)
    max_y = max(artwork_h_mm, contour_origin_y_mm + cut_h_mm)
    union_w = max(0.5, max_x - min_x)
    union_h = max(0.5, max_y - min_y)

    scale = float(max_content_px) / max(union_w, union_h)
    content_w = max(64, int(round(union_w * scale)))
    content_h = max(64, int(round(union_h * scale)))

    canvas_w = max(360, content_w + margin_px * 2)
    canvas_h = max(300, content_h + margin_px * 2 + footer_px)
    offset_x = (canvas_w - content_w) * 0.5 - min_x * scale
    offset_y = (canvas_h - footer_px - content_h) * 0.5 - min_y * scale

    return {
        "scale": scale,
        "canvas_w": canvas_w,
        "canvas_h": canvas_h,
        "offset_x": offset_x,
        "offset_y": offset_y,
    }


def render_proof_pngs(
    trimmed_rgba: np.ndarray,
    artwork_w_mm: float,
    artwork_h_mm: float,
    cut_w_mm: float,
    cut_h_mm: float,
    contour_origin_x_mm: float,
    contour_origin_y_mm: float,
    bezier_subpaths: list[BezierSubpath],
    *,
    offset_mm: float = 0.0,
    effective_dpi: float = 300.0,
    client_preview_path: Path | None = None,
    tech_proof_path: Path | None = None,
) -> tuple[bool, bool]:
    """
    Xuất bản sạch (không đường dao) và bản kỹ thuật (có đường bế hồng + kích thước mm).
    Trả về `(saved_client, saved_tech)`.
    """
    saved_client = False
    saved_tech = False

    if client_preview_path is not None:
        geom = _prepare_canvas_geometry(
            artwork_w_mm,
            artwork_h_mm,
            cut_w_mm,
            cut_h_mm,
            contour_origin_x_mm,
            contour_origin_y_mm,
            max_content_px=760,
            margin_px=44,
            footer_px=0,
        )
        scale = float(geom["scale"])
        cw = int(geom["canvas_w"])
        ch = int(geom["canvas_h"])
        ox = float(geom["offset_x"])
        oy = float(geom["offset_y"])

        bg = _make_checkerboard(cw, ch, tile=16)
        art_w_px = max(1, int(round(artwork_w_mm * scale)))
        art_h_px = max(1, int(round(artwork_h_mm * scale)))
        resized = cv2.resize(trimmed_rgba, (art_w_px, art_h_px), interpolation=cv2.INTER_AREA)
        composited = _alpha_composite_on_bg(bg, resized, int(round(ox)), int(round(oy)))

        client_preview_path.parent.mkdir(parents=True, exist_ok=True)
        Image.fromarray(composited).save(client_preview_path, format="PNG", compress_level=1)
        saved_client = True

    if tech_proof_path is not None:
        footer_h = 46
        geom = _prepare_canvas_geometry(
            artwork_w_mm,
            artwork_h_mm,
            cut_w_mm,
            cut_h_mm,
            contour_origin_x_mm,
            contour_origin_y_mm,
            max_content_px=760,
            margin_px=48,
            footer_px=footer_h,
        )
        scale = float(geom["scale"])
        cw = int(geom["canvas_w"])
        ch = int(geom["canvas_h"])
        ox = float(geom["offset_x"])
        oy = float(geom["offset_y"])

        bg = _make_checkerboard(cw, ch, tile=16)
        art_w_px = max(1, int(round(artwork_w_mm * scale)))
        art_h_px = max(1, int(round(artwork_h_mm * scale)))
        resized = cv2.resize(trimmed_rgba, (art_w_px, art_h_px), interpolation=cv2.INTER_AREA)
        composited = _alpha_composite_on_bg(bg, resized, int(round(ox)), int(round(oy)))

        # Vẽ đường bế màu hồng (#ec4899) đúng tọa độ mm thật lên bản kỹ thuật
        cut_ox = ox + contour_origin_x_mm * scale
        cut_oy = oy + contour_origin_y_mm * scale
        for sp in bezier_subpaths:
            pts_mm = sample_bezier_subpath(sp, steps_per_segment=14)
            if len(pts_mm) < 3:
                continue
            poly_px = np.array(
                [[int(round(cut_ox + px * scale)), int(round(cut_oy + py * scale))] for px, py in pts_mm],
                dtype=np.int32,
            )
            cv2.polylines(composited, [poly_px], isClosed=True, color=(236, 72, 153), thickness=2, lineType=cv2.LINE_AA)

        # Thanh thông số kỹ thuật gọn ở đáy ảnh
        composited[ch - footer_h : ch, :] = (15, 23, 42)
        summary = (
            f"Art: {artwork_w_mm:.1f}x{artwork_h_mm:.1f}mm  |  "
            f"Cut: {cut_w_mm:.1f}x{cut_h_mm:.1f}mm  |  "
            f"Offset: {offset_mm:+.1f}mm  |  "
            f"{round(effective_dpi)} DPI"
        )
        cv2.putText(
            composited,
            summary,
            (18, ch - 16),
            cv2.FONT_HERSHEY_SIMPLEX,
            0.52,
            (248, 250, 252),
            1,
            cv2.LINE_AA,
        )

        tech_proof_path.parent.mkdir(parents=True, exist_ok=True)
        Image.fromarray(composited).save(tech_proof_path, format="PNG", compress_level=1)
        saved_tech = True

    return saved_client, saved_tech
