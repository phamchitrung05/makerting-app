"""
Căn giữa toàn khối bình trên tờ giấy & sắp xếp thứ tự chạy dao Snake Path (`path_sorter.py`).

Khớp trực tiếp với cơ chế cắt thực tế của máy bế Malibu Print (`file cut.plt` đo ở Task I0):
dao bế chạy zíc-zắc liên tục qua từng cột/hàng để giảm tối đa hành trình nhấc dao (Pen Up).
"""

from __future__ import annotations

from app.features.imposition.services.nesting.models import Placement, SafeBox


def compute_bounding_box(placements: list[Placement]) -> SafeBox | None:
    if not placements:
        return None
    min_x = min(p.x_mm for p in placements)
    min_y = min(p.y_mm for p in placements)
    max_x = max(p.x_mm + p.width_mm for p in placements)
    max_y = max(p.y_mm + p.height_mm for p in placements)
    return SafeBox(x=min_x, y=min_y, width=max_x - min_x, height=max_y - min_y)


def center_placements_in_box(placements: list[Placement], safe: SafeBox) -> SafeBox | None:
    """Dịch toàn bộ khối tem vào chính giữa `safe` và trả về hộp bao mới sau căn giữa."""
    bbox = compute_bounding_box(placements)
    if bbox is None:
        return None

    dx = safe.x + (safe.width - bbox.width) * 0.5 - bbox.x
    dy = safe.y + (safe.height - bbox.height) * 0.5 - bbox.y

    for p in placements:
        p.x_mm = round(p.x_mm + dx, 4)
        p.y_mm = round(p.y_mm + dy, 4)

    return SafeBox(
        x=round(bbox.x + dx, 4),
        y=round(bbox.y + dy, 4),
        width=round(bbox.width, 4),
        height=round(bbox.height, 4),
    )


def apply_snake_path_order(placements: list[Placement], axis: str = "column") -> list[Placement]:
    """
    Sắp xếp `placements` theo đường chạy dao zíc-zắc (`Snake Path`):
    - `axis="column"`: đi từ trái sang phải theo từng nhóm cột (cột chẵn đi từ trên xuống dưới,
      cột lẻ đi từ dưới lên trên) — tối ưu cho máy bế nạp giấy dọc.
    - `axis="row"`: đi từ trên xuống dưới theo từng nhóm hàng (hàng chẵn trái→phải, hàng lẻ phải→trái).
    """
    if not placements:
        return []

    # Gán index hiển thị ổn định (từ trên xuống dưới, trái sang phải)
    visual_sorted = sorted(placements, key=lambda p: (round(p.center_y_mm, 2), round(p.center_x_mm, 2)))
    for i, p in enumerate(visual_sorted, start=1):
        p.index = i

    # Gom nhóm theo dải tọa độ (sai số gom băng = 45% kích thước trung bình con tem)
    if axis == "row":
        band_tol = max(1.0, sum(p.height_mm for p in placements) / len(placements) * 0.45)
        primary_fn = lambda p: p.center_y_mm
        secondary_fn = lambda p: p.center_x_mm
    else:
        band_tol = max(1.0, sum(p.width_mm for p in placements) / len(placements) * 0.45)
        primary_fn = lambda p: p.center_x_mm
        secondary_fn = lambda p: p.center_y_mm

    ordered_by_primary = sorted(placements, key=primary_fn)
    bands: list[list[Placement]] = []
    band_anchor = 0.0

    for item in ordered_by_primary:
        val = primary_fn(item)
        if not bands or abs(val - band_anchor) > band_tol:
            bands.append([item])
            band_anchor = val
        else:
            bands[-1].append(item)

    snake_ordered: list[Placement] = []
    for b_idx, band in enumerate(bands):
        reverse = (b_idx % 2) == 1
        band_sorted = sorted(band, key=secondary_fn, reverse=reverse)
        snake_ordered.extend(band_sorted)

    for order_num, p in enumerate(snake_ordered, start=1):
        p.cut_order = order_num

    return snake_ordered
