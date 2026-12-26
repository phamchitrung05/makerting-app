"""
Trích đường viền vector từ kênh alpha của ảnh tem (`extractor.py`).

- Dùng `cv2.findContours` (`RETR_CCOMP` khi bật tách lỗ trong để phân rõ biên ngoài & lỗ con,
  `RETR_EXTERNAL` khi chỉ lấy biên ngoài).
- Chuẩn hóa hệ tọa độ **cạnh pixel** (`±0.5 px` trong không gian pixel bằng `PyclipperOffset` `JT_MITER`)
  rồi quy đổi chính xác theo `mm_per_px = artwork_mm / trim_px` để tránh sai số hụt 1 pixel (T01, T02, T14).
- Hỗ trợ `close_gap_mm` (đóng khe nhỏ trên bản sao mask nhị phân bằng morphology, không ảnh hưởng ảnh in)
  và lọc nhiễu theo diện tích thực `min_area_mm2` (giữ được dấu tiếng Việt & chi tiết nhỏ).
"""

from __future__ import annotations

from dataclasses import dataclass, field

import cv2
import numpy as np
import pyclipper

PX_CLIPPER_SCALE = 100.0  # Độ chính xác 0.01 pixel khi mở rộng từ tâm pixel ra cạnh pixel


@dataclass
class ExtractedContourGroup:
    """Một đối tượng độc lập gồm biên ngoài (`outer_mm`) và danh sách lỗ con trực tiếp (`holes_mm`)."""

    outer_mm: np.ndarray
    holes_mm: list[np.ndarray] = field(default_factory=list)


def _polygon_area_mm2(pts: np.ndarray) -> float:
    if len(pts) < 3:
        return 0.0
    x = pts[:, 0]
    y = pts[:, 1]
    return 0.5 * float(abs(np.dot(x, np.roll(y, -1)) - np.dot(y, np.roll(x, -1))))


def _expand_pixel_contour_to_edges(
    cnt: np.ndarray,
    *,
    pad_px: int,
    is_hole: bool,
    w: int,
    h: int,
) -> np.ndarray | None:
    """
    Chuyển contour tâm pixel của OpenCV sang đúng đường biên **cạnh pixel** `[0..w] × [0..h]`:
    - Điểm tâm pixel `(cx, cy)` nằm tại `(cx - pad_px + 0.5, cy - pad_px + 0.5)`.
    - Biên ngoài mở rộng `+0.5 px` ra đúng mép ngoài của pixel; lỗ trong co `-0.5 px` vào đúng mép lỗ.
    """
    raw_pts = cnt.reshape(-1, 2).astype(np.float64)
    if len(raw_pts) < 3:
        return None

    centers = raw_pts - float(pad_px) + 0.5
    scaled = [
        [int(round(float(x) * PX_CLIPPER_SCALE)), int(round(float(y) * PX_CLIPPER_SCALE))]
        for x, y in centers
    ]

    area = pyclipper.Area(scaled)
    if abs(area) < 1.0:
        # Vùng quá mảnh (vd nét 1px) → dùng hộp bao cạnh pixel của nó
        x0 = max(0.0, float(centers[:, 0].min()) - 0.5)
        y0 = max(0.0, float(centers[:, 1].min()) - 0.5)
        x1 = min(float(w), float(centers[:, 0].max()) + 0.5)
        y1 = min(float(h), float(centers[:, 1].max()) + 0.5)
        if x1 - x0 <= 0.1 or y1 - y0 <= 0.1:
            return None
        return np.array([[x0, y0], [x1, y0], [x1, y1], [x0, y1]], dtype=np.float64)

    if area < 0:
        scaled.reverse()

    pco = pyclipper.PyclipperOffset(miter_limit=2.0)
    pco.AddPath(scaled, pyclipper.JT_MITER, pyclipper.ET_CLOSEDPOLYGON)
    delta = (-0.5 if is_hole else 0.5) * PX_CLIPPER_SCALE
    solution = pco.Execute(delta)

    if not solution:
        pts_px = centers
    else:
        best_path = max(solution, key=lambda p: abs(pyclipper.Area(p)))
        pts_px = np.array(
            [[p[0] / PX_CLIPPER_SCALE, p[1] / PX_CLIPPER_SCALE] for p in best_path],
            dtype=np.float64,
        )

    if len(pts_px) < 3:
        return None

    pts_px[:, 0] = np.clip(pts_px[:, 0], 0.0, float(w))
    pts_px[:, 1] = np.clip(pts_px[:, 1], 0.0, float(h))
    return pts_px


def _fallback_full_rect(artwork_width_mm: float, artwork_height_mm: float) -> ExtractedContourGroup:
    return ExtractedContourGroup(
        outer_mm=np.array(
            [
                [0.0, 0.0],
                [artwork_width_mm, 0.0],
                [artwork_width_mm, artwork_height_mm],
                [0.0, artwork_height_mm],
            ],
            dtype=np.float64,
        ),
        holes_mm=[],
    )


def extract_contour_groups_mm(
    alpha: np.ndarray,
    artwork_width_mm: float,
    artwork_height_mm: float,
    *,
    include_holes: bool = False,
    min_area_mm2: float = 0.25,
    close_gap_mm: float = 0.0,
) -> list[ExtractedContourGroup]:
    """
    Trích danh sách đối tượng độc lập (`ExtractedContourGroup`) gồm biên ngoài và các lỗ con
    theo đơn vị milimét trong hệ tọa độ `[0..artwork_width_mm, 0..artwork_height_mm]`.
    """
    h, w = alpha.shape[:2]
    if h == 0 or w == 0:
        return []

    sx = artwork_width_mm / float(w)
    sy = artwork_height_mm / float(h)

    binary = (alpha > 127).astype(np.uint8) * 255

    # Tính bán kính đóng khe (nếu bật) trên bản sao mask nhị phân — tuyệt đối không chạm vào ảnh in
    close_r_px = 0
    if close_gap_mm > 0.01:
        min_scale = max(min(sx, sy), 1e-6)
        close_r_px = min(150, max(1, int(round((close_gap_mm * 0.5) / min_scale))))

    pad_px = max(2, close_r_px + 2)
    padded = cv2.copyMakeBorder(binary, pad_px, pad_px, pad_px, pad_px, cv2.BORDER_CONSTANT, value=0)

    if close_r_px > 0:
        ksize = 2 * close_r_px + 1
        kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (ksize, ksize))
        padded = cv2.morphologyEx(padded, cv2.MORPH_CLOSE, kernel)

    mode = cv2.RETR_CCOMP if include_holes else cv2.RETR_EXTERNAL
    contours, hierarchy = cv2.findContours(padded, mode, cv2.CHAIN_APPROX_SIMPLE)

    if not contours or hierarchy is None:
        return [_fallback_full_rect(artwork_width_mm, artwork_height_mm)]

    hier = hierarchy[0]
    outer_groups: dict[int, tuple[float, ExtractedContourGroup]] = {}
    children_by_parent: dict[int, list[int]] = {}

    for idx in range(len(contours)):
        parent_idx = int(hier[idx][3])
        if parent_idx == -1:
            pts_px = _expand_pixel_contour_to_edges(
                contours[idx],
                pad_px=pad_px,
                is_hole=False,
                w=w,
                h=h,
            )
            if pts_px is None:
                continue
            pts_mm = np.column_stack([pts_px[:, 0] * sx, pts_px[:, 1] * sy])
            area_mm2 = _polygon_area_mm2(pts_mm)
            if area_mm2 >= min_area_mm2:
                outer_groups[idx] = (area_mm2, ExtractedContourGroup(outer_mm=pts_mm, holes_mm=[]))
        elif include_holes:
            children_by_parent.setdefault(parent_idx, []).append(idx)

    if include_holes:
        for parent_idx, child_indices in children_by_parent.items():
            parent_entry = outer_groups.get(parent_idx)
            if parent_entry is None:
                continue
            group = parent_entry[1]
            for child_idx in child_indices:
                hole_px = _expand_pixel_contour_to_edges(
                    contours[child_idx],
                    pad_px=pad_px,
                    is_hole=True,
                    w=w,
                    h=h,
                )
                if hole_px is None:
                    continue
                hole_mm = np.column_stack([hole_px[:, 0] * sx, hole_px[:, 1] * sy])
                if _polygon_area_mm2(hole_mm) >= min_area_mm2:
                    group.holes_mm.append(hole_mm)

    if not outer_groups:
        return [_fallback_full_rect(artwork_width_mm, artwork_height_mm)]

    ordered = sorted(outer_groups.values(), key=lambda pair: pair[0], reverse=True)
    return [grp for _, grp in ordered]


def extract_contours_mm(
    alpha: np.ndarray,
    artwork_width_mm: float,
    artwork_height_mm: float,
    *,
    include_holes: bool = False,
    min_area_mm2: float = 0.25,
    close_gap_mm: float = 0.0,
) -> list[np.ndarray]:
    """Wrapper tương thích ngược trả danh sách phẳng các đa giác (biên ngoài trước, lỗ sau)."""
    groups = extract_contour_groups_mm(
        alpha,
        artwork_width_mm,
        artwork_height_mm,
        include_holes=include_holes,
        min_area_mm2=min_area_mm2,
        close_gap_mm=close_gap_mm,
    )
    flat: list[np.ndarray] = []
    for g in groups:
        flat.append(g.outer_mm)
        if include_holes:
            flat.extend(g.holes_mm)
    return flat
