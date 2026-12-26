"""
Bộ lập kế hoạch số tờ (`set_planner.py`).

Hỗ trợ đầy đủ 3 chế độ nghiệp vụ của xưởng Malibu Print:
1. `single`: 1 mẫu lặp lại (tính `sheets = ceil(qty / N)`, thực nhận, dư, % hao hụt).
2. `equal_set`: Bộ `K` mẫu cùng kích thước có số lượng bằng nhau (*Step & Repeat Set*).
3. `multi_item`: Nhiều nội dung cùng kích thước nhưng khác số lượng (vd mẫu A, B, C / đơn Cơm Nắm):
   - Mặc định đã chốt: `separate_sheets` — tách riêng số tờ từng mẫu (`tờ_i = ceil(SL_i / N)`),
     tổng số tờ `T = ∑ tờ_i` dùng để tra bậc giá `DC-A3`.
   - Hỗ trợ tùy chọn `combined_sheets` (`ceil(∑ SL_i / N)`) khi người dùng chủ động bật gộp tờ.
"""

from __future__ import annotations

import math

from app.features.imposition.schemas.layout import (
    ItemSheetBreakdownOut,
    LayoutCalculateRequest,
    SheetPlanOut,
)


def _waste_pct(requested: int, actual: int) -> float:
    if actual <= 0:
        return 0.0
    surplus = max(0, actual - requested)
    return round((surplus / actual) * 100.0, 2)


def build_sheet_plan(request: LayoutCalculateRequest, items_per_sheet: int) -> SheetPlanOut:
    """Tính kế hoạch chia tờ và tổng số tờ cần in dựa trên `items_per_sheet`."""
    policy = request.multi_item_policy

    if items_per_sheet <= 0:
        total_req = (
            sum(item.quantity for item in request.items)
            if request.items
            else (
                (request.equal_set_count or 0) * (request.equal_sets_quantity or 0)
                if request.equal_set_count and request.equal_sets_quantity
                else (request.quantity or 0)
            )
        )
        mode = (
            "multi_item"
            if request.items
            else ("equal_set" if request.equal_set_count and request.equal_sets_quantity else "single")
        )
        return SheetPlanOut(
            mode=mode,
            multi_item_policy=policy,
            total_requested_items=total_req,
            total_sheets=0,
            total_actual_items=0,
            total_surplus_items=0,
            waste_percent=0.0,
            breakdown=[],
        )

    # 1. Chế độ nhiều nội dung khác số lượng (A, B, C...)
    if request.items:
        breakdown: list[ItemSheetBreakdownOut] = []
        total_requested = sum(it.quantity for it in request.items)

        if policy == "separate_sheets":
            total_sheets = 0
            total_actual = 0
            for it in request.items:
                sheets_i = math.ceil(it.quantity / items_per_sheet)
                actual_i = sheets_i * items_per_sheet
                surplus_i = actual_i - it.quantity
                total_sheets += sheets_i
                total_actual += actual_i
                breakdown.append(
                    ItemSheetBreakdownOut(
                        label=it.label,
                        requested_qty=it.quantity,
                        items_per_sheet=items_per_sheet,
                        sheets_needed=sheets_i,
                        actual_qty=actual_i,
                        surplus_qty=surplus_i,
                    )
                )
        else:
            # combined_sheets: gộp chung tổng số lượng trên cùng mặt bằng tờ
            total_sheets = math.ceil(total_requested / items_per_sheet)
            total_actual = total_sheets * items_per_sheet
            for it in request.items:
                breakdown.append(
                    ItemSheetBreakdownOut(
                        label=it.label,
                        requested_qty=it.quantity,
                        items_per_sheet=items_per_sheet,
                        sheets_needed=math.ceil(it.quantity / items_per_sheet),
                        actual_qty=it.quantity,
                        surplus_qty=0,
                    )
                )

        total_surplus = max(0, total_actual - total_requested)
        return SheetPlanOut(
            mode="multi_item",
            multi_item_policy=policy,
            total_requested_items=total_requested,
            total_sheets=total_sheets,
            total_actual_items=total_actual,
            total_surplus_items=total_surplus,
            waste_percent=_waste_pct(total_requested, total_actual),
            breakdown=breakdown,
        )

    # 2. Chế độ bộ K mẫu số lượng bằng nhau (Step & Repeat Set)
    if request.equal_set_count and request.equal_sets_quantity:
        set_count = request.equal_set_count
        sets_qty = request.equal_sets_quantity
        total_requested = set_count * sets_qty

        if policy == "separate_sheets":
            sheets_per_design = math.ceil(sets_qty / items_per_sheet)
            total_sheets = sheets_per_design * set_count
            total_actual = total_sheets * items_per_sheet
            breakdown = [
                ItemSheetBreakdownOut(
                    label=f"Mẫu {idx + 1}",
                    requested_qty=sets_qty,
                    items_per_sheet=items_per_sheet,
                    sheets_needed=sheets_per_design,
                    actual_qty=sheets_per_design * items_per_sheet,
                    surplus_qty=sheets_per_design * items_per_sheet - sets_qty,
                )
                for idx in range(set_count)
            ]
        else:
            # Gộp bộ trên cùng tờ nếu 1 tờ chứa được ít nhất 1 bộ nguyên vẹn
            if items_per_sheet >= set_count:
                sets_per_sheet = items_per_sheet // set_count
                total_sheets = math.ceil(sets_qty / sets_per_sheet)
                actual_sets = total_sheets * sets_per_sheet
                total_actual = actual_sets * set_count
            else:
                total_sheets = math.ceil(total_requested / items_per_sheet)
                total_actual = total_sheets * items_per_sheet
            breakdown = [
                ItemSheetBreakdownOut(
                    label=f"Bộ {set_count} mẫu (mỗi mẫu {sets_qty} tem)",
                    requested_qty=total_requested,
                    items_per_sheet=items_per_sheet,
                    sheets_needed=total_sheets,
                    actual_qty=total_actual,
                    surplus_qty=max(0, total_actual - total_requested),
                )
            ]

        total_surplus = max(0, total_actual - total_requested)
        return SheetPlanOut(
            mode="equal_set",
            multi_item_policy=policy,
            total_requested_items=total_requested,
            total_sheets=total_sheets,
            total_actual_items=total_actual,
            total_surplus_items=total_surplus,
            waste_percent=_waste_pct(total_requested, total_actual),
            breakdown=breakdown,
        )

    # 3. Chế độ 1 mẫu lặp lại
    req_qty = request.quantity if request.quantity is not None else items_per_sheet
    sheets_needed = math.ceil(req_qty / items_per_sheet)
    actual_qty = sheets_needed * items_per_sheet
    surplus_qty = max(0, actual_qty - req_qty)

    return SheetPlanOut(
        mode="single",
        multi_item_policy=policy,
        total_requested_items=req_qty,
        total_sheets=sheets_needed,
        total_actual_items=actual_qty,
        total_surplus_items=surplus_qty,
        waste_percent=_waste_pct(req_qty, actual_qty),
        breakdown=[
            ItemSheetBreakdownOut(
                label="Mẫu 1",
                requested_qty=req_qty,
                items_per_sheet=items_per_sheet,
                sheets_needed=sheets_needed,
                actual_qty=actual_qty,
                surplus_qty=surplus_qty,
            )
        ],
    )
