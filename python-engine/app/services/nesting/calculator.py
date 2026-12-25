"""
Bộ điều phối tính toán bình bài thuần số học (`calculator.py`).

Dùng chung 1 bộ não duy nhất cho:
- Agent Hoa / `AiWorkflow` (báo giá nhanh `< 20ms`, `include_placements=False` hoặc `True`).
- Giao diện Web Studio kiểu Illustrator & bộ xuất PDF/PLT sản xuất.
"""

from __future__ import annotations

import math
import time

from app.schemas.layout import (
    BoxMM,
    EffectiveItemOut,
    LayoutCalculateRequest,
    LayoutCalculateResponse,
    PlacementOut,
    StrategyCandidateOut,
)
from app.services.nesting.circle_solver import generate_circle_candidates
from app.services.nesting.freeform_solver import generate_freeform_candidates
from app.services.nesting.models import LayoutCandidate, SafeBox
from app.services.nesting.path_sorter import (
    apply_snake_path_order,
    center_placements_in_box,
    compute_bounding_box,
)
from app.services.nesting.rect_solver import generate_rect_candidates
from app.services.nesting.set_planner import build_sheet_plan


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
    Tính kích thước thành phẩm đường bế thực tế:
    - `cut_size`: kích thước khách nhập đã là kích thước đường bế.
    - `artwork_size`: kích thước khách nhập là phần hình in ⇒ cộng thêm `2 * offset_mm`
      (để có viền trắng bao quanh, vd hình 40mm + offset 1mm → bế 42mm).
    """
    item = request.item
    w = item.width_mm
    h = item.height_mm if item.height_mm is not None else item.width_mm

    if item.dimension_mode == "artwork_size":
        w = max(1.0, w + 2.0 * item.offset_mm)
        h = max(1.0, h + 2.0 * item.offset_mm)

    return round(w, 4), round(h, 4)


def _single_item_area(shape: str, w: float, h: float) -> float:
    if shape in ("circle", "ellipse"):
        return math.pi * (w * 0.5) * (h * 0.5)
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

    # Chọn số con/tờ cao nhất; nếu bằng nhau ưu tiên chiến lược đơn giản hơn (priority nhỏ hơn)
    return sorted(candidates, key=lambda c: (-c.count, c.priority))[0]


def calculate_layout(request: LayoutCalculateRequest) -> LayoutCalculateResponse:
    started = time.perf_counter()

    safe = resolve_safe_box(request)
    eff_w, eff_h = resolve_effective_item_size(request)
    shape = request.item.shape

    if shape in ("circle", "ellipse"):
        candidates = generate_circle_candidates(
            safe,
            eff_w,
            eff_h,
            request.gap_x_mm,
            request.gap_y_mm,
            allow_rotation=request.allow_rotation,
        )
    elif shape == "freeform" and request.item.contour_polygon_mm:
        candidates = generate_freeform_candidates(
            safe,
            request.item.contour_polygon_mm,
            request.gap_x_mm,
            request.gap_y_mm,
            allow_rotation=request.allow_rotation,
        )
    else:
        candidates = generate_rect_candidates(
            safe,
            eff_w,
            eff_h,
            request.gap_x_mm,
            request.gap_y_mm,
            allow_rotation=request.allow_rotation,
            allow_guillotine=request.allow_guillotine,
        )

    winner = _pick_winner(candidates, request.layout_mode)
    placements = winner.placements

    if request.center_block and placements:
        used_bbox = center_placements_in_box(placements, safe)
    else:
        used_bbox = compute_bounding_box(placements)

    ordered = apply_snake_path_order(placements, axis=request.snake_axis)

    sheet_area = request.sheet.width_mm * request.sheet.height_mm
    item_area = _single_item_area(shape, eff_w, eff_h)

    utilization_pct = round((len(ordered) * item_area / sheet_area) * 100.0, 2) if sheet_area > 0 else 0.0
    safe_util_pct = round((len(ordered) * item_area / safe.area) * 100.0, 2) if safe.area > 0 else 0.0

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
    )
