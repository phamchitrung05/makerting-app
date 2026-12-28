"""
Bộ điều phối tính toán bình bài thuần số học (`calculator.py`).

Dùng chung 1 bộ não duy nhất cho:
- Agent Hoa / `AiWorkflow` (báo giá nhanh `< 20ms`, `include_placements=False` hoặc `True`).
- Giao diện Web Studio kiểu Illustrator & bộ xuất PDF/PLT sản xuất.
"""

from __future__ import annotations

from functools import lru_cache
import math
import time

from app.features.imposition.schemas.layout import (
    BoxMM,
    CutlineStyle,
    EffectiveItemOut,
    LayoutCalculateRequest,
    LayoutCalculateResponse,
    PlacementOut,
    SharedCutLineOut,
    StrategyCandidateOut,
)
from app.features.imposition.services.export.shared_cutline_builder import build_shared_grid_cutlines
from app.features.imposition.services.nesting.circle_solver import generate_circle_candidates
from app.features.imposition.services.nesting.freeform_solver import (
    generate_freeform_candidates,
    normalize_freeform_polygon,
)
from app.features.imposition.services.nesting.keepout import (
    compute_inscribed_inner_boxes,
    filter_placements_for_keepouts,
    usable_area_without_keepouts,
)
from app.features.imposition.services.nesting.models import LayoutCandidate, Placement, SafeBox
from app.features.imposition.services.nesting.path_sorter import (
    apply_snake_path_order,
    center_placements_in_box,
    compute_bounding_box,
)
from app.features.imposition.services.nesting.rect_solver import generate_rect_candidates
from app.features.imposition.services.nesting.set_planner import build_sheet_plan


def resolve_safe_box(request: LayoutCalculateRequest) -> SafeBox:
    sheet = request.sheet
    if sheet.safe_box_mm is not None:
        return SafeBox(
            x=sheet.safe_box_mm.x,
            y=sheet.safe_box_mm.y,
            width=sheet.safe_box_mm.width,
            height=sheet.safe_box_mm.height,
        )

    return SafeBox(
        x=sheet.margin_left_mm,
        y=sheet.margin_top_mm,
        width=sheet.width_mm - sheet.margin_left_mm - sheet.margin_right_mm,
        height=sheet.height_mm - sheet.margin_top_mm - sheet.margin_bottom_mm,
    )


def resolve_effective_item_size(request: LayoutCalculateRequest) -> tuple[float, float]:
    """
    Tính kích thước vỏ bao vật lý thực tế để bình bài không chồng đè:
    - `cut_size`: kích thước truyền vào đã là vỏ bao thành phẩm.
    - `artwork_size`: kích thước truyền vào là hình in; khi `offset_mm > 0` cộng thêm `2 * offset_mm`
      (viền trắng ngoài hình); khi `offset_mm < 0` đường bế thụt vào trong nên vỏ bao vật lý vẫn giữ
      nguyên bằng kích thước hình in để các hình không đè lên nhau.
    """
    item = request.item
    w = item.width_mm
    h = item.height_mm if item.height_mm is not None else item.width_mm

    if item.dimension_mode == "artwork_size":
        outward_offset = max(0.0, item.offset_mm)
        w = max(1.0, w + 2.0 * outward_offset)
        h = max(1.0, h + 2.0 * outward_offset)

    return round(w, 4), round(h, 4)


def _single_item_area(
    shape: str,
    w: float,
    h: float,
    freeform_poly: "np.ndarray | None" = None,
) -> float:
    if shape in ("circle", "ellipse"):
        return math.pi * (w * 0.5) * (h * 0.5)
    if shape == "freeform" and freeform_poly is not None and len(freeform_poly) >= 3:
        x = freeform_poly[:, 0]
        y = freeform_poly[:, 1]
        poly_area = 0.5 * float(abs((x * y[[*range(1, len(y)), 0]]).sum() - (y * x[[*range(1, len(x)), 0]]).sum()))
        if poly_area > 1e-4:
            return min(poly_area, w * h)
    return w * h


def _pick_winner(
    candidates: list[LayoutCandidate],
    requested_mode: str,
) -> LayoutCandidate:
    if not candidates:
        return LayoutCandidate(strategy="none", placements=[])

    if requested_mode != "auto":
        for cand in candidates:
            if cand.strategy == requested_mode:
                return cand

    # Chọn số con/tờ cao nhất; nếu bằng nhau ưu tiên bố cục nguyên vẹn (ít con bị cắt góc) và chiến lược đơn giản hơn
    return sorted(candidates, key=lambda c: (-c.count, c.dropped_count, c.priority))[0]


def resolve_keepout_rects(request: LayoutCalculateRequest) -> list[SafeBox]:
    return [
        SafeBox(x=k.x, y=k.y, width=k.width, height=k.height)
        for k in request.sheet.keepout_rects_mm
    ]


def _generate_candidates_for_box(
    box: SafeBox,
    request: LayoutCalculateRequest,
    shape: str,
    eff_w: float,
    eff_h: float,
) -> list[LayoutCandidate]:
    if shape in ("circle", "ellipse"):
        return generate_circle_candidates(
            box,
            eff_w,
            eff_h,
            request.gap_x_mm,
            request.gap_y_mm,
            allow_rotation=request.allow_rotation,
        )
    if shape == "freeform" and request.item.contour_polygon_mm:
        return generate_freeform_candidates(
            box,
            request.item.contour_polygon_mm,
            request.gap_x_mm,
            request.gap_y_mm,
            allow_rotation=request.allow_rotation,
            min_width_mm=eff_w,
            min_height_mm=eff_h,
        )
    return generate_rect_candidates(
        box,
        eff_w,
        eff_h,
        request.gap_x_mm,
        request.gap_y_mm,
        allow_rotation=request.allow_rotation,
        allow_guillotine=request.allow_guillotine,
    )


def _evaluate_candidates_with_keepouts(
    outer: SafeBox,
    keepouts: list[SafeBox],
    request: LayoutCalculateRequest,
    shape: str,
    eff_w: float,
    eff_h: float,
    freeform_poly=None,
) -> list[LayoutCandidate]:
    """
    Khi có `keepout_rects` (vd 4 góc dấu bon từ `Assist Layer`):
    - Chạy các chiến lược trên cả `outer` (căn giữa trong `outer` trước rồi lọc tem chạm góc)
      và trên các hình chữ nhật nội tiếp không khuyết (`inner_boxes`, căn giữa trong `inner_box`).
    - Giữ biến thể tốt nhất cho mỗi chiến lược: ưu tiên số con nhiều nhất, bằng nhau ưu tiên
      bố cục nguyên vẹn (không bị khuyết góc).
    """
    best_by_strategy: dict[str, tuple[LayoutCandidate, int]] = {}

    def _consider(cand: LayoutCandidate, dropped_count: int) -> None:
        existing = best_by_strategy.get(cand.strategy)
        cand_key = (-cand.count, dropped_count, cand.priority)
        if existing is None:
            best_by_strategy[cand.strategy] = (cand, dropped_count)
            return
        prev_cand, prev_dropped = existing
        prev_key = (-prev_cand.count, prev_dropped, prev_cand.priority)
        if cand_key < prev_key:
            best_by_strategy[cand.strategy] = (cand, dropped_count)

    # 1. Thử trên toàn khung bao ngoài `outer` (căn giữa trước rồi lọc các con chạm keepout)
    for cand in _generate_candidates_for_box(outer, request, shape, eff_w, eff_h):
        pls = cand.placements
        if request.center_block and pls:
            center_placements_in_box(pls, outer)
        valid_pls = filter_placements_for_keepouts(pls, keepouts, shape, polygon_mm=freeform_poly)
        dropped = len(pls) - len(valid_pls)
        _consider(
            LayoutCandidate(
                strategy=cand.strategy,
                placements=valid_pls,
                priority=cand.priority,
                dropped_count=dropped,
            ),
            dropped_count=dropped,
        )

    # 2. Thử trên các vùng chữ nhật nội tiếp sạch (0 con bị cắt góc)
    for inner in compute_inscribed_inner_boxes(outer, keepouts):
        for cand in _generate_candidates_for_box(inner, request, shape, eff_w, eff_h):
            pls = cand.placements
            if request.center_block and pls:
                center_placements_in_box(pls, inner)
            _consider(cand, dropped_count=0)

    return [pair[0] for pair in best_by_strategy.values()]


def _clone_candidates(raw_candidates: tuple[tuple[str, int, int, tuple[tuple[float, float, float, float, float, int, int], ...]], ...]) -> list[LayoutCandidate]:
    """Khôi phục danh sách `LayoutCandidate` độc lập từ snapshot bất biến trong `@lru_cache`."""
    out: list[LayoutCandidate] = []
    for strategy, priority, dropped_count, raw_pls in raw_candidates:
        pls = [
            Placement(
                x_mm=p[0],
                y_mm=p[1],
                width_mm=p[2],
                height_mm=p[3],
                rotation_deg=p[4],
                row=p[5],
                col=p[6],
            )
            for p in raw_pls
        ]
        out.append(
            LayoutCandidate(
                strategy=strategy,
                placements=pls,
                priority=priority,
                dropped_count=dropped_count,
            )
        )
    return out


@lru_cache(maxsize=256)
def _solve_geometry_cached(
    safe_tuple: tuple[float, float, float, float],
    keepouts_tuple: tuple[tuple[float, float, float, float], ...],
    shape: str,
    eff_w: float,
    eff_h: float,
    gap_x_mm: float,
    gap_y_mm: float,
    allow_rotation: bool,
    allow_guillotine: bool,
    center_block: bool,
    poly_tuple: tuple[tuple[float, float], ...] | None,
) -> tuple[tuple[tuple[str, int, int, tuple[tuple[float, float, float, float, float, int, int], ...]], ...], float, float]:
    """
    Cache LRU kết quả giải hình học (`pyclipper` / tổ ong / đảo đầu 180° / lọc vùng bon `keepouts`)
    theo chữ ký hình học bất biến. Khi đổi chất liệu báo giá, số lượng hoặc chế độ `layout_mode`
    trên cùng kích thước, kết quả trả về trong `< 0.5 ms` mà không phải chạy lại `pyclipper`.
    """
    safe = SafeBox(*safe_tuple)
    keepouts = [SafeBox(*k) for k in keepouts_tuple]
    poly_list = [list(pt) for pt in poly_tuple] if poly_tuple else None

    freeform_poly = None
    if shape == "freeform" and poly_list:
        norm = normalize_freeform_polygon(poly_list, min_width_mm=eff_w, min_height_mm=eff_h)
        if norm is not None:
            freeform_poly = norm[0]

    def _gen_box(box: SafeBox) -> list[LayoutCandidate]:
        if shape in ("circle", "ellipse"):
            return generate_circle_candidates(
                box,
                eff_w,
                eff_h,
                gap_x_mm,
                gap_y_mm,
                allow_rotation=allow_rotation,
            )
        if shape == "freeform" and poly_list:
            return generate_freeform_candidates(
                box,
                poly_list,
                gap_x_mm,
                gap_y_mm,
                allow_rotation=allow_rotation,
                min_width_mm=eff_w,
                min_height_mm=eff_h,
            )
        return generate_rect_candidates(
            box,
            eff_w,
            eff_h,
            gap_x_mm,
            gap_y_mm,
            allow_rotation=allow_rotation,
            allow_guillotine=allow_guillotine,
        )

    if keepouts:
        best_by_strategy: dict[str, tuple[LayoutCandidate, int]] = {}

        def _consider(cand: LayoutCandidate, dropped_count: int) -> None:
            existing = best_by_strategy.get(cand.strategy)
            cand_key = (-cand.count, dropped_count, cand.priority)
            if existing is None or cand_key < (-existing[0].count, existing[1], existing[0].priority):
                best_by_strategy[cand.strategy] = (cand, dropped_count)

        for cand in _gen_box(safe):
            pls = cand.placements
            if center_block and pls:
                center_placements_in_box(pls, safe)
            valid_pls = filter_placements_for_keepouts(pls, keepouts, shape, polygon_mm=freeform_poly)
            dropped = len(pls) - len(valid_pls)
            _consider(
                LayoutCandidate(
                    strategy=cand.strategy,
                    placements=valid_pls,
                    priority=cand.priority,
                    dropped_count=dropped,
                ),
                dropped_count=dropped,
            )

        for inner in compute_inscribed_inner_boxes(safe, keepouts):
            for cand in _gen_box(inner):
                pls = cand.placements
                if center_block and pls:
                    center_placements_in_box(pls, inner)
                _consider(cand, dropped_count=0)

        candidates = [pair[0] for pair in best_by_strategy.values()]
    else:
        candidates = _gen_box(safe)
        if center_block:
            for cand in candidates:
                if cand.placements:
                    center_placements_in_box(cand.placements, safe)

    frozen = tuple(
        (
            c.strategy,
            c.priority,
            c.dropped_count,
            tuple(
                (p.x_mm, p.y_mm, p.width_mm, p.height_mm, p.rotation_deg, p.row, p.col)
                for p in c.placements
            ),
        )
        for c in candidates
    )
    usable_safe_area = usable_area_without_keepouts(safe, keepouts)
    item_area = _single_item_area(shape, eff_w, eff_h, freeform_poly=freeform_poly)
    return frozen, usable_safe_area, item_area


def calculate_layout(request: LayoutCalculateRequest) -> LayoutCalculateResponse:
    started = time.perf_counter()

    safe = resolve_safe_box(request)
    keepouts = resolve_keepout_rects(request)
    eff_w, eff_h = resolve_effective_item_size(request)
    shape = request.item.shape

    safe_tuple = (round(safe.x, 4), round(safe.y, 4), round(safe.width, 4), round(safe.height, 4))
    keepouts_tuple = tuple(
        (round(k.x, 4), round(k.y, 4), round(k.width, 4), round(k.height, 4))
        for k in keepouts
    )
    poly_tuple: tuple[tuple[float, float], ...] | None = None
    if shape == "freeform" and request.item.contour_polygon_mm:
        poly_tuple = tuple(
            (round(float(pt[0]), 3), round(float(pt[1]), 3))
            for pt in request.item.contour_polygon_mm
            if len(pt) >= 2
        )

    frozen_candidates, usable_safe_area, item_area = _solve_geometry_cached(
        safe_tuple,
        keepouts_tuple,
        shape,
        eff_w,
        eff_h,
        round(float(request.gap_x_mm), 4),
        round(float(request.gap_y_mm), 4),
        bool(request.allow_rotation),
        bool(request.allow_guillotine),
        bool(request.center_block),
        poly_tuple,
    )

    candidates = _clone_candidates(frozen_candidates)
    winner = _pick_winner(candidates, request.layout_mode)
    placements = winner.placements
    used_bbox = compute_bounding_box(placements)

    ordered = apply_snake_path_order(placements, axis=request.snake_axis)

    sheet_area = request.sheet.width_mm * request.sheet.height_mm

    utilization_pct = round((len(ordered) * item_area / sheet_area) * 100.0, 2) if sheet_area > 0 else 0.0
    safe_util_pct = round((len(ordered) * item_area / usable_safe_area) * 100.0, 2) if usable_safe_area > 0 else 0.0

    candidate_summaries = [
        StrategyCandidateOut(
            strategy=c.strategy,
            items_per_sheet=c.count,
            utilization_percent=round((c.count * item_area / sheet_area) * 100.0, 2) if sheet_area > 0 else 0.0,
        )
        for c in sorted(candidates, key=lambda c: (-c.count, c.priority))
    ]

    plan = build_sheet_plan(request, len(ordered))

    placement_outs: list[PlacementOut] = []
    if request.include_placements:
        placement_outs = [
            PlacementOut(
                index=p.index,
                cut_order=p.cut_order,
                x_mm=round(p.x_mm, 3),
                y_mm=round(p.y_mm, 3),
                center_x_mm=round(p.center_x_mm, 3),
                center_y_mm=round(p.center_y_mm, 3),
                width_mm=round(p.width_mm, 3),
                height_mm=round(p.height_mm, 3),
                rotation_deg=p.rotation_deg,
                row=p.row,
                col=p.col,
            )
            for p in ordered
        ]

    shared_cut_lines_out: list[SharedCutLineOut] = []
    effective_cutline_style: CutlineStyle = "per_item"
    effective_overcut_mm = 0.0
    if (
        request.cutline_style == "shared_grid"
        and shape == "rectangle"
        and (request.gap_x_mm <= 0.01 or request.gap_y_mm <= 0.01)
        and ordered
    ):
        effective_cutline_style = "shared_grid"
        effective_overcut_mm = round(max(0.0, min(5.0, float(request.cutline_overcut_mm))), 3)
        shared_lines = build_shared_grid_cutlines(
            ordered,
            request.sheet.width_mm,
            request.sheet.height_mm,
            keepouts=keepouts,
            overcut_mm=effective_overcut_mm,
        )
        shared_cut_lines_out = [
            SharedCutLineOut(
                x1_mm=ln.x1_mm,
                y1_mm=ln.y1_mm,
                x2_mm=ln.x2_mm,
                y2_mm=ln.y2_mm,
                orientation=ln.orientation,
            )
            for ln in shared_lines
        ]

    elapsed_ms = round((time.perf_counter() - started) * 1000.0, 3)

    return LayoutCalculateResponse(
        ok=True,
        elapsed_ms=elapsed_ms,
        sheet_mm={"width": request.sheet.width_mm, "height": request.sheet.height_mm},
        safe_box_mm=BoxMM(
            x=round(safe.x, 3),
            y=round(safe.y, 3),
            width=round(safe.width, 3),
            height=round(safe.height, 3),
        ),
        effective_item_mm=EffectiveItemOut(
            shape=shape,
            width_mm=eff_w,
            height_mm=eff_h,
        ),
        selected_strategy=winner.strategy,
        items_per_sheet=len(ordered),
        utilization_percent=utilization_pct,
        safe_area_utilization_percent=safe_util_pct,
        used_bbox_mm=(
            BoxMM(
                x=round(used_bbox.x, 3),
                y=round(used_bbox.y, 3),
                width=round(used_bbox.width, 3),
                height=round(used_bbox.height, 3),
            )
            if used_bbox is not None
            else None
        ),
        candidates=candidate_summaries,
        plan=plan,
        placements=placement_outs,
        cutline_style=effective_cutline_style,
        cutline_overcut_mm=effective_overcut_mm,
        shared_cut_lines=shared_cut_lines_out,
    )
