"""
Bộ kiểm thử Task I2 — Thuật toán bình bài thuần số học (`/layout/calculate`).

Kiểm chứng:
- Đối chiếu trực tiếp với mẫu thật Malibu Print (`Ø42mm` trên khổ `330×420mm` → 72 con/tờ).
- Không bao giờ chồng lấn & 100% nằm trong `safe_box_mm` với các kích thước phổ biến
  (`3×3`, `4×4`, `5×5`, `6×6`, `4×6`, `5×8 cm`).
- 2-Block Guillotine vượt lưới đơn thuần `0°`/`90°` trên kích thước lệch.
- Variable-Pitch Honeycomb ép thêm hàng vượt Honeycomb `60°` cố định mà vẫn giữ đủ khe bế.
- Quy tắc tách tờ từng mẫu (`A, B, C`) đã chốt + chế độ gộp tờ + bộ N mẫu bằng nhau.
- Căn giữa khối bình, đường dao Snake Path ngắn hơn quét thường, và tốc độ `< 20ms`.
"""

from __future__ import annotations

import math

import pytest
from fastapi.testclient import TestClient

from app.main import create_app
from app.features.imposition.schemas.layout import (
    BoxMM,
    ItemSpec,
    LayoutCalculateRequest,
    MultiItemRequest,
    SheetSpec,
)
from app.features.imposition.services.nesting.calculator import calculate_layout

MALIBU_330X420_SAFE = BoxMM(x=12.0, y=2.5, width=306.0, height=415.0)


def _assert_valid_non_overlapping(res, *, shape: str, gap_x: float, gap_y: float) -> None:
    safe = res.safe_box_mm
    tol = 0.05  # Sai số làm tròn tọa độ hiển thị 0.05 mm

    assert res.items_per_sheet == len(res.placements)
    for p in res.placements:
        assert p.x_mm >= safe.x - tol
        assert p.y_mm >= safe.y - tol
        assert p.x_mm + p.width_mm <= safe.x + safe.width + tol
        assert p.y_mm + p.height_mm <= safe.y + safe.height + tol

    pls = res.placements
    for i in range(len(pls)):
        a = pls[i]
        for j in range(i + 1, len(pls)):
            b = pls[j]
            if shape == "circle":
                dist = math.hypot(a.center_x_mm - b.center_x_mm, a.center_y_mm - b.center_y_mm)
                min_dist = (a.width_mm + b.width_mm) * 0.5 + min(gap_x, gap_y)
                assert dist >= min_dist - tol, f"Circle overlap #{i}-#{j}: {dist:.3f} < {min_dist:.3f}"
            elif shape == "ellipse":
                ax = (a.width_mm + b.width_mm) * 0.5 + gap_x
                ay = (a.height_mm + b.height_mm) * 0.5 + gap_y
                norm = ((a.center_x_mm - b.center_x_mm) / ax) ** 2 + ((a.center_y_mm - b.center_y_mm) / ay) ** 2
                assert norm >= 1.0 - 0.01, f"Ellipse overlap #{i}-#{j}: norm={norm:.4f}"
            else:
                sep_x = max(b.x_mm - (a.x_mm + a.width_mm), a.x_mm - (b.x_mm + b.width_mm))
                sep_y = max(b.y_mm - (a.y_mm + a.height_mm), a.y_mm - (b.y_mm + b.height_mm))
                assert sep_x >= gap_x - tol or sep_y >= gap_y - tol, (
                    f"Rect overlap #{i}-#{j}: sep_x={sep_x:.3f}, sep_y={sep_y:.3f}"
                )


def test_matches_real_malibu_factory_sample_72_stickers_42mm_circle() -> None:
    """
    Đối chiếu trực tiếp file thực tế `banh Bo Nhi Do` (Task I0):
    Hình tròn 40mm + offset 1mm → bế Ø42mm, gap 1mm trên phôi 330×420 (vùng an toàn 306×415mm)
    phải đạt đúng 72 con/tờ kiểu Honeycomb 11 hàng (7-6-7-6...).
    """
    req = LayoutCalculateRequest(
        sheet=SheetSpec(width_mm=330.0, height_mm=420.0, safe_box_mm=MALIBU_330X420_SAFE),
        item=ItemSpec(shape="circle", width_mm=40.0, offset_mm=1.0, dimension_mode="artwork_size"),
        gap_x_mm=1.0,
        gap_y_mm=1.0,
        quantity=500,
    )
    res = calculate_layout(req)

    assert res.effective_item_mm.width_mm == 42.0
    assert res.items_per_sheet == 72
    assert res.selected_strategy in ("honeycomb_h", "honeycomb_var_h")
    assert res.plan.total_sheets == math.ceil(500 / 72)  # 7 tờ (504 tem)
    assert res.plan.total_actual_items == 504
    _assert_valid_non_overlapping(res, shape="circle", gap_x=1.0, gap_y=1.0)


@pytest.mark.parametrize(
    ("shape", "w_mm", "h_mm", "min_expected"),
    [
        ("rectangle", 30.0, 30.0, 108),  # 3×3 cm trên 306×415, gap 2mm → 9×13 = 117
        ("rectangle", 40.0, 40.0, 63),   # 4×4 cm → 7×9 = 63
        ("rectangle", 50.0, 50.0, 40),   # 5×5 cm → 5×8 = 40
        ("rectangle", 60.0, 60.0, 24),   # 6×6 cm (gap 2mm: 5*60+4*2=308 > 306) → 4×6 = 24
        ("rectangle", 40.0, 60.0, 42),   # 4×6 cm → 7×6 = 42 hoặc 5×9 = 45 (grid_90/guillotine!)
        ("rectangle", 50.0, 80.0, 28),   # 5×8 cm → 5×5=25 vs 3×8=24 vs 2-block >= 28!
        ("circle", 30.0, 30.0, 117),     # Ø3 cm honeycomb > lưới vuông
        ("circle", 40.0, 40.0, 68),      # Ø4 cm honeycomb > 63 lưới vuông
        ("circle", 50.0, 50.0, 44),      # Ø5 cm honeycomb > 40 lưới vuông
        ("circle", 60.0, 60.0, 30),      # Ø6 cm
        ("ellipse", 40.0, 60.0, 45),     # Oval 4×6 cm
    ],
)
def test_common_sticker_sizes_optimal_and_non_overlapping(
    shape: str,
    w_mm: float,
    h_mm: float,
    min_expected: int,
) -> None:
    req = LayoutCalculateRequest(
        sheet=SheetSpec(width_mm=330.0, height_mm=420.0, safe_box_mm=MALIBU_330X420_SAFE),
        item=ItemSpec(shape=shape, width_mm=w_mm, height_mm=h_mm),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
    )
    res = calculate_layout(req)

    assert res.items_per_sheet >= min_expected
    assert res.elapsed_ms < 20.0
    _assert_valid_non_overlapping(res, shape=shape, gap_x=2.0, gap_y=2.0)


def test_guillotine_2block_beats_pure_0_and_90_grid() -> None:
    """50×80 mm trên vùng 306×415 (gap 2mm): grid_0=25, grid_90=24, nhưng 2-Block Guillotine ghép dải bù được > 25!"""
    req = LayoutCalculateRequest(
        sheet=SheetSpec(width_mm=330.0, height_mm=420.0, safe_box_mm=MALIBU_330X420_SAFE),
        item=ItemSpec(shape="rectangle", width_mm=50.0, height_mm=80.0),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
    )
    res = calculate_layout(req)
    by_strategy = {c.strategy: c.items_per_sheet for c in res.candidates}

    assert res.selected_strategy == "guillotine_2block"
    assert res.items_per_sheet > max(by_strategy["grid_0"], by_strategy["grid_90"])
    _assert_valid_non_overlapping(res, shape="rectangle", gap_x=2.0, gap_y=2.0)


def test_variable_pitch_honeycomb_squeezes_extra_row_without_overlap() -> None:
    """
    Với vùng 300×200mm, hình tròn Ø50mm, gap 2mm (S=52mm):
    - Honeycomb cố định 60°: 5 con/hàng ngang (5*52-2=258mm, dư tới 42mm ngang), dy=45.03mm → 4 hàng (5+4+5+4=18 con).
    - Variable-Pitch giãn ngang tận dụng 42mm dư (px≈62.5mm) kéo giảm dy≈41.5mm → ép lên được 5 hàng hoặc nhiều hơn!
    """
    req = LayoutCalculateRequest(
        sheet=SheetSpec(
            width_mm=300.0,
            height_mm=210.0,
            safe_box_mm=BoxMM(x=0.0, y=0.0, width=300.0, height=210.0),
        ),
        item=ItemSpec(shape="circle", width_mm=50.0),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
    )
    res = calculate_layout(req)
    by_strategy = {c.strategy: c.items_per_sheet for c in res.candidates}

    assert by_strategy["honeycomb_var_h"] > by_strategy["honeycomb_h"]
    assert res.items_per_sheet == max(by_strategy.values())
    _assert_valid_non_overlapping(res, shape="circle", gap_x=2.0, gap_y=2.0)


def test_multi_item_separate_sheets_policy_locked_by_user() -> None:
    """
    Quy tắc tách tờ từng mẫu (A, B, C cùng size 50×50mm, 40 con/tờ):
    - Mẫu A: 100 tem → ceil(100/40) = 3 tờ (thực nhận 120, dư 20)
    - Mẫu B:  50 tem → ceil(50/40)  = 2 tờ (thực nhận 80, dư 30)
    - Mẫu C: 200 tem → ceil(200/40) = 5 tờ (thực nhận 200, dư 0)
    - Tổng: 10 tờ (thực nhận 400 tem).
    """
    req = LayoutCalculateRequest(
        sheet=SheetSpec(width_mm=330.0, height_mm=420.0, safe_box_mm=MALIBU_330X420_SAFE),
        item=ItemSpec(shape="rectangle", width_mm=50.0, height_mm=50.0),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
        items=[
            MultiItemRequest(label="Vị Bò Sốt Tiêu", quantity=100),
            MultiItemRequest(label="Vị Cá Ngừ Mayo", quantity=50),
            MultiItemRequest(label="Vị Gà Teriyaki", quantity=200),
        ],
    )
    res = calculate_layout(req)

    assert res.items_per_sheet == 40
    assert res.plan.mode == "multi_item"
    assert res.plan.multi_item_policy == "separate_sheets"
    assert res.plan.total_requested_items == 350
    assert res.plan.total_sheets == 10
    assert res.plan.total_actual_items == 400
    assert res.plan.total_surplus_items == 50
    assert [(b.label, b.sheets_needed, b.actual_qty) for b in res.plan.breakdown] == [
        ("Vị Bò Sốt Tiêu", 3, 120),
        ("Vị Cá Ngừ Mayo", 2, 80),
        ("Vị Gà Teriyaki", 5, 200),
    ]

    # Kiểm chứng chế độ gộp tờ nếu chủ động truyền combined_sheets
    req_combined = req.model_copy(update={"multi_item_policy": "combined_sheets"})
    res_combined = calculate_layout(req_combined)
    assert res_combined.plan.total_sheets == math.ceil(350 / 40)  # 9 tờ


def test_equal_set_planner_separate_and_combined() -> None:
    req_sep = LayoutCalculateRequest(
        sheet=SheetSpec(width_mm=330.0, height_mm=420.0, safe_box_mm=MALIBU_330X420_SAFE),
        item=ItemSpec(shape="rectangle", width_mm=50.0, height_mm=50.0),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
        equal_set_count=4,
        equal_sets_quantity=60,
        multi_item_policy="separate_sheets",
    )
    res_sep = calculate_layout(req_sep)
    assert res_sep.plan.mode == "equal_set"
    assert res_sep.plan.total_sheets == 4 * math.ceil(60 / 40)  # 8 tờ

    req_comb = req_sep.model_copy(update={"multi_item_policy": "combined_sheets"})
    res_comb = calculate_layout(req_comb)
    # 40 con/tờ / 4 mẫu = 10 bộ/tờ → 60 bộ cần đúng 6 tờ
    assert res_comb.plan.total_sheets == 6


def test_centering_and_snake_path_reduces_travel_distance() -> None:
    req = LayoutCalculateRequest(
        sheet=SheetSpec(width_mm=330.0, height_mm=420.0, safe_box_mm=MALIBU_330X420_SAFE),
        item=ItemSpec(shape="rectangle", width_mm=50.0, height_mm=50.0),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
        center_block=True,
        snake_axis="column",
    )
    res = calculate_layout(req)

    # Kiểm tra căn giữa đối xứng trong safe_box_mm
    assert res.used_bbox_mm is not None
    left_pad = res.used_bbox_mm.x - res.safe_box_mm.x
    right_pad = (res.safe_box_mm.x + res.safe_box_mm.width) - (res.used_bbox_mm.x + res.used_bbox_mm.width)
    top_pad = res.used_bbox_mm.y - res.safe_box_mm.y
    bottom_pad = (res.safe_box_mm.y + res.safe_box_mm.height) - (res.used_bbox_mm.y + res.used_bbox_mm.height)
    assert abs(left_pad - right_pad) < 0.05
    assert abs(top_pad - bottom_pad) < 0.05

    # Hành trình cắt Snake Path phải ngắn hơn hẳn quét cột 1 chiều thông thường
    snake_pts = [(p.center_x_mm, p.center_y_mm) for p in res.placements]
    naive_pts = [
        (p.center_x_mm, p.center_y_mm)
        for p in sorted(res.placements, key=lambda p: (round(p.center_x_mm, 2), round(p.center_y_mm, 2)))
    ]

    def total_dist(pts: list[tuple[float, float]]) -> float:
        return sum(math.hypot(pts[i + 1][0] - pts[i][0], pts[i + 1][1] - pts[i][1]) for i in range(len(pts) - 1))

    assert [p.cut_order for p in res.placements] == list(range(1, len(res.placements) + 1))
    assert total_dist(snake_pts) < total_dist(naive_pts)


def test_http_layout_calculate_endpoint_auth_and_fast_quote(monkeypatch: pytest.MonkeyPatch) -> None:
    monkeypatch.delenv("IMPOSITION_ENGINE_TOKEN", raising=False); monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "layout-token-xyz")
    client = TestClient(create_app())

    payload = {
        "sheet": {
            "width_mm": 330,
            "height_mm": 420,
            "safe_box_mm": {"x": 12, "y": 2.5, "width": 306, "height": 415},
        },
        "item": {"shape": "circle", "width_mm": 50},
        "gap_x_mm": 2,
        "gap_y_mm": 2,
        "quantity": 300,
        "include_placements": False,
    }

    assert client.post("/api/imposition/layout/calculate", json=payload).status_code == 401

    res = client.post(
        "/api/imposition/layout/calculate",
        headers={"X-Internal-Token": "layout-token-xyz"},
        json=payload,
    )
    assert res.status_code == 200
    body = res.json()
    assert body["ok"] is True
    assert body["items_per_sheet"] >= 44
    assert body["placements"] == []
    assert body["elapsed_ms"] < 20.0


def test_assist_layer_keepouts_unlock_77_circles_42mm_without_hitting_bon_marks() -> None:
    """
    Với đa giác vùng bế thực đọc từ `Assist Layer` của phôi `bon-330x420-malibu.pdf`:
    - Khung bao ngoài `325 × 415 mm` (gốc `2.5, 2.5`) + 4 ô khuyết góc `9.5 × 6 mm`.
    - Hình tròn `Ø42mm` (`gap = 0`) phải đạt đúng 77 con/tờ (`11 hàng × 7 cột` so le)
      và 0 con nào chạm 4 ô khuyết góc dấu bon!
    """
    assist_outer = BoxMM(x=2.5, y=2.5, width=325.0, height=415.0)
    keepouts = [
        BoxMM(x=2.5, y=6.0, width=9.5, height=6.0),
        BoxMM(x=318.0, y=6.0, width=9.5, height=6.0),
        BoxMM(x=2.5, y=408.0, width=9.5, height=6.0),
        BoxMM(x=318.0, y=408.0, width=9.5, height=6.0),
    ]

    req = LayoutCalculateRequest(
        sheet=SheetSpec(
            width_mm=330.0,
            height_mm=420.0,
            safe_box_mm=assist_outer,
            keepout_rects_mm=keepouts,
        ),
        item=ItemSpec(shape="circle", width_mm=42.0, offset_mm=-1.0, dimension_mode="cut_size"),
        gap_x_mm=0.0,
        gap_y_mm=0.0,
    )
    res = calculate_layout(req)

    assert res.items_per_sheet == 77
    _assert_valid_non_overlapping(res, shape="circle", gap_x=0.0, gap_y=0.0)

    # Xác nhận tuyệt đối 0 con tem nào chạm 4 ô khuyết góc bon
    for p in res.placements:
        r = p.width_mm * 0.5
        for k in keepouts:
            nx = min(max(p.center_x_mm, k.x), k.x + k.width)
            ny = min(max(p.center_y_mm, k.y), k.y + k.height)
            assert math.hypot(p.center_x_mm - nx, p.center_y_mm - ny) >= r - 0.05


def test_assist_layer_keepouts_drop_only_conflicting_rect_corners() -> None:
    """
    Tem vuông 30×30mm (`gap = 2mm`) trên `Assist Layer` 325×415mm + 4 khuyết góc:
    - Cắt cứng `306×415` chỉ được `9 × 13 = 117` con.
    - Khung thực `325×415` xếp `10 × 13 = 130` con rồi bỏ 4 góc chạm bon → `126` con (tăng +9 con/tờ)
      và tuyệt đối không tem nào đè vào 4 vùng khuyết!
    """
    assist_outer = BoxMM(x=2.5, y=2.5, width=325.0, height=415.0)
    keepouts = [
        BoxMM(x=2.5, y=6.0, width=9.5, height=6.0),
        BoxMM(x=318.0, y=6.0, width=9.5, height=6.0),
        BoxMM(x=2.5, y=408.0, width=9.5, height=6.0),
        BoxMM(x=318.0, y=408.0, width=9.5, height=6.0),
    ]

    req = LayoutCalculateRequest(
        sheet=SheetSpec(
            width_mm=330.0,
            height_mm=420.0,
            safe_box_mm=assist_outer,
            keepout_rects_mm=keepouts,
        ),
        item=ItemSpec(shape="rectangle", width_mm=30.0, height_mm=30.0),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
    )
    res = calculate_layout(req)

    assert res.items_per_sheet == 126
    _assert_valid_non_overlapping(res, shape="rectangle", gap_x=2.0, gap_y=2.0)

    for p in res.placements:
        for k in keepouts:
            no_hit = (
                p.x_mm + p.width_mm <= k.x + 0.05
                or p.x_mm >= k.x + k.width - 0.05
                or p.y_mm + p.height_mm <= k.y + 0.05
                or p.y_mm >= k.y + k.height - 0.05
            )
            assert no_hit, f"Rect {p} collided with keepout {k}"
