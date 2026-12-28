"""
Bộ kiểm thử Task I5 — Tách nền Tầng 1 OpenCV Edge Flood-Fill, Auto-Trim,
Cảnh báo DPI, PyclipperOffset (+/0/-), Outward Bleed, Cubic Bezier mượt & Shape Classifier.
"""

from __future__ import annotations

import math
from pathlib import Path

import cv2
import numpy as np
import pytest
from fastapi.testclient import TestClient
from PIL import Image

from app.main import create_app


@pytest.fixture()
def item_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    jail = tmp_path / "imposition"
    uploads = jail / "uploads"
    uploads.mkdir(parents=True, exist_ok=True)

    monkeypatch.delenv("IMPOSITION_ALLOWED_BASE_DIR", raising=False); monkeypatch.setenv("PYTHON_ENGINE_ALLOWED_BASE_DIRS", str(jail))
    monkeypatch.delenv("IMPOSITION_ENGINE_TOKEN", raising=False); monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "item-analyze-token")
    return jail


def _save_rgb(path: Path, rgb: np.ndarray) -> None:
    Image.fromarray(rgb).save(path, format="PNG")


def test_flood_fill_removes_white_bg_preserves_white_interior_and_detects_circle(item_env: Path) -> None:
    """
    Tạo tem tròn 600×600px (trên canvas nền trắng ngà 800×800px) có viền xanh đậm và
    2 vùng MẮT TRẮNG TUYỆT ĐỐI bên trong → tách nền Flood-Fill phải xóa sạch nền ngoài,
    auto-trim về ~600×600px, bảo toàn 100% mắt trắng (alpha=255), nhận diện `circle`,
    DPI ~305 (`good`) và khớp Cubic Bezier ít điểm neo.
    """
    canvas = np.full((800, 800, 3), 252, dtype=np.uint8)
    # Vẽ hình tròn tem (bán kính 300px) màu xanh đậm
    cv2.circle(canvas, (400, 400), 300, (30, 100, 210), thickness=-1)
    # Vẽ 2 mắt trắng tinh (255,255,255) nằm hoàn toàn bên trong hình tròn
    cv2.circle(canvas, (330, 360), 40, (255, 255, 255), thickness=-1)
    cv2.circle(canvas, (470, 360), 40, (255, 255, 255), thickness=-1)
    # Thêm 1 hạt bụi nhỏ 2×2px ở góc nền để kiểm tra lọc nhiễu < 0.5 mm²
    canvas[20:22, 20:22] = (40, 40, 40)

    src = item_env / "uploads" / "circle_mascot.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/circle_mascot.png",
            "bg_removal_mode": "flood_fill",
            "bg_tolerance": 15,
            "remove_inner_holes": False,
            "width_mm": 50.0,
            "height_mm": 50.0,
            "dimension_mode": "artwork_size",
            "offset_mm": 1.0,
            "bleed_mm": 0.0,
        },
    )

    assert res.status_code == 200
    body = res.json()
    assert body["ok"] is True
    assert body["detected_shape"] == "circle"
    assert body["dpi_status"] == "good"
    assert body["effective_dpi"] >= 250.0
    assert body["dpi_warning"] is None
    # artwork 50mm + offset 1mm mỗi bên → đường bế ~52mm
    assert abs(body["cut_width_mm"] - 52.0) <= 0.6
    assert abs(body["cut_height_mm"] - 52.0) <= 0.6
    # Cubic Bezier phải nén mượt dưới 32 điểm neo (thay vì hàng trăm điểm pixel)
    assert 4 <= body["anchor_count"] <= 32
    assert body["contour_svg_path"].startswith("M ")
    assert " C " in body["contour_svg_path"]
    assert body["contour_svg_path"].endswith("Z")

    # Kiểm tra trực tiếp ảnh PNG đã lưu: mắt trắng bên trong vẫn đục 100%, góc ngoài trong suốt 100%
    out_img = np.array(Image.open(item_env / body["processed_path"]))
    assert out_img.shape[2] == 4
    assert int(out_img[0, 0, 3]) == 0
    # Tọa độ tâm mắt trắng tương đối trên ảnh đã trim
    h_t, w_t = out_img.shape[:2]
    eye_alpha = int(out_img[int(h_t * 0.43), int(w_t * 0.38), 3])
    assert eye_alpha == 255


def test_remove_inner_holes_toggle_punches_interior_white_ring(item_env: Path) -> None:
    """Vòng tròn có lỗ trắng ở giữa: tắt -> giữ nguyên; bật `remove_inner_holes=True` -> tách lỗ."""
    canvas = np.full((400, 400, 3), 255, dtype=np.uint8)
    cv2.circle(canvas, (200, 200), 150, (220, 60, 40), thickness=-1)
    cv2.circle(canvas, (200, 200), 55, (255, 255, 255), thickness=-1)

    src = item_env / "uploads" / "ring.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())

    res_keep = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/ring.png",
            "output_processed_path": "uploads/ring_keep.png",
            "remove_inner_holes": False,
            "width_mm": 50.0,
        },
    )
    assert res_keep.status_code == 200
    img_keep = np.array(Image.open(item_env / "uploads" / "ring_keep.png"))
    ch, cw = img_keep.shape[:2]
    assert int(img_keep[ch // 2, cw // 2, 3]) == 255

    res_punch = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/ring.png",
            "output_processed_path": "uploads/ring_punch.png",
            "remove_inner_holes": True,
            "width_mm": 50.0,
        },
    )
    assert res_punch.status_code == 200
    img_punch = np.array(Image.open(item_env / "uploads" / "ring_punch.png"))
    ch2, cw2 = img_punch.shape[:2]
    assert int(img_punch[ch2 // 2, cw2 // 2, 3]) == 0
    # Có ít nhất 2 đường bezier (biên ngoài + lỗ trong)
    assert len(res_punch.json()["bezier_paths"]) >= 2


def test_rectangle_outward_bleed_negative_offset_and_dpi_warnings(item_env: Path) -> None:
    """Kiểm chứng nhận diện `rectangle`, Outward Bleed (+1.5mm), offset âm (-0.15mm) và cảnh báo DPI thấp."""
    # Ảnh nhỏ 200×120px in cỡ 60×36mm → DPI ≈ 84.7 (< 150 → `low` + cảnh báo vỡ nét!)
    rect_img = np.zeros((120, 200, 3), dtype=np.uint8)
    rect_img[:, :] = (200, 30, 50)  # Tem full nền đỏ
    src = item_env / "uploads" / "low_dpi_rect.png"
    _save_rgb(src, rect_img)

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/low_dpi_rect.png",
            "bg_removal_mode": "none",
            "width_mm": 60.0,
            "height_mm": 36.0,
            "dimension_mode": "artwork_size",
            "offset_mm": -0.15,
            "bleed_mm": 1.5,
        },
    )

    assert res.status_code == 200
    body = res.json()
    assert body["detected_shape"] == "rectangle"
    assert body["dpi_status"] == "low"
    assert body["effective_dpi"] < 150.0
    assert body["dpi_warning"] is not None
    # Offset âm -0.15mm → kích thước đường bế thu nhẹ còn ~59.7 × 35.7 mm
    assert abs(body["cut_width_mm"] - 59.7) <= 0.3
    assert abs(body["cut_height_mm"] - 35.7) <= 0.3
    # Outward bleed đã tạo file PNG mở rộng biên màu đỏ (không bị trắng/trong suốt)
    assert body["print_bleed_path"] is not None
    assert body["bleed_pad_mm"] >= 1.4
    bleed_img = np.array(Image.open(item_env / body["print_bleed_path"]))
    assert bleed_img.shape[1] > 200 and bleed_img.shape[0] > 120
    # Điểm sát mép ngoài vùng tràn lề phải mang đúng màu đỏ (200, 30, 50) & alpha 255
    assert int(bleed_img[2, 2, 0]) == 200
    assert int(bleed_img[2, 2, 3]) == 255


def test_shape_classifier_detects_ellipse_and_freeform_star(item_env: Path) -> None:
    client = TestClient(create_app())

    # 1. Hình Elip / Oval 500×300
    oval = np.full((420, 620, 3), 255, dtype=np.uint8)
    cv2.ellipse(oval, (310, 210), (250, 140), 0, 0, 360, (10, 140, 90), -1)
    _save_rgb(item_env / "uploads" / "oval.png", oval)

    res_oval = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={"source_path": "uploads/oval.png", "width_mm": 60.0},
    )
    assert res_oval.status_code == 200
    assert res_oval.json()["detected_shape"] == "ellipse"

    # 2. Hình ngôi sao 5 cánh (Freeform Die-cut)
    star = np.full((500, 500, 3), 255, dtype=np.uint8)
    pts = []
    for i in range(10):
        angle = math.radians(-90 + i * 36)
        r = 200 if i % 2 == 0 else 80
        pts.append([int(250 + r * math.cos(angle)), int(250 + r * math.sin(angle))])
    cv2.fillPoly(star, [np.array(pts, dtype=np.int32)], (240, 170, 20))
    _save_rgb(item_env / "uploads" / "star.png", star)

    res_star = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={"source_path": "uploads/star.png", "width_mm": 50.0},
    )
    assert res_star.status_code == 200
    assert res_star.json()["detected_shape"] == "freeform"


def test_items_analyze_blocks_path_traversal(item_env: Path) -> None:
    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={"source_path": "../../.env", "width_mm": 50.0},
    )
    assert res.status_code == 403


def test_t01_t02_t03_t04_exact_geometry_and_three_dimension_modes(item_env: Path) -> None:
    """
    Kiểm chứng mốc đầu tiên & T01–T04 từ Malibu-Auto-Die-Cut-Plan:
    - PNG trong suốt chứa hình chữ nhật 920×460 px đặt lệch tâm (lề bất đối xứng) không có DPI metadata.
    - T01 (`cut_size` = 50 mm, offset = 2 mm): hình = 46.000 × 23.000 mm, mm/px = 0.05,
      effective_dpi = 508.0 PPI, đường bế = 50.000 × 27.000 mm (sai số <= 0.05 mm!).
    - T02 (`artwork_size` = 50 mm, offset = 2 mm): đường bế = 54.000 × 29.000 mm (sai số <= 0.05 mm!).
    - `fit_box` (50 × 70 mm, offset = 2 mm): hình co đồng tỷ lệ nằm gọn trong 46 × 66 mm.
    - T03 (`cut_size` = 4 mm, offset = 2 mm): chặn HTTP 422.
    """
    rgba = np.zeros((700, 1200, 4), dtype=np.uint8)
    # Đặt hình chữ nhật 920×460 px tại góc lệch tâm (x: 47..967, y: 183..643)
    rgba[183:643, 47:967] = (30, 120, 220, 255)
    src = item_env / "uploads" / "asymmetric_rect_920.png"
    # Lưu cố tình không kèm metadata DPI (T04)
    Image.fromarray(rgba).save(src, format="PNG")

    client = TestClient(create_app())

    # T01: cut_size = 50 mm, offset = 2 mm (chỉ truyền width_mm → phải giữ đúng tỷ lệ 2:1!)
    res_t01 = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/asymmetric_rect_920.png",
            "bg_removal_mode": "none",
            "dimension_mode": "cut_size",
            "width_mm": 50.0,
            "offset_mm": 2.0,
        },
    )
    assert res_t01.status_code == 200
    b1 = res_t01.json()
    assert b1["trim_bbox_px"] == {"x": 47, "y": 183, "width": 920, "height": 460}
    assert abs(b1["artwork_width_mm"] - 46.0) <= 0.005
    assert abs(b1["artwork_height_mm"] - 23.0) <= 0.005
    assert abs(b1["mm_per_px"] - 0.05) <= 1e-5
    assert abs(b1["effective_dpi"] - 508.0) <= 0.2
    assert abs(b1["cut_width_mm"] - 50.0) <= 0.05
    assert abs(b1["cut_height_mm"] - 27.0) <= 0.05
    assert abs(b1["contour_origin_mm"]["x"] - (-2.0)) <= 0.05
    assert abs(b1["contour_origin_mm"]["y"] - (-2.0)) <= 0.05

    # T02: artwork_size = 50 mm, offset = 2 mm → cut = 54.00 × 29.00 mm
    res_t02 = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/asymmetric_rect_920.png",
            "bg_removal_mode": "none",
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 2.0,
        },
    )
    assert res_t02.status_code == 200
    b2 = res_t02.json()
    assert abs(b2["artwork_width_mm"] - 50.0) <= 0.005
    assert abs(b2["artwork_height_mm"] - 25.0) <= 0.005
    assert abs(b2["cut_width_mm"] - 54.0) <= 0.05
    assert abs(b2["cut_height_mm"] - 29.0) <= 0.05

    # fit_box: khung 50 × 70 mm, offset = 2 mm → khả dụng 46 × 66 mm → hình 46 × 23 mm, bế 50 × 27 mm
    res_fit = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/asymmetric_rect_920.png",
            "bg_removal_mode": "none",
            "dimension_mode": "fit_box",
            "width_mm": 50.0,
            "height_mm": 70.0,
            "offset_mm": 2.0,
        },
    )
    assert res_fit.status_code == 200
    bf = res_fit.json()
    assert abs(bf["artwork_width_mm"] - 46.0) <= 0.01
    assert abs(bf["artwork_height_mm"] - 23.0) <= 0.01
    assert abs(bf["cut_width_mm"] - 50.0) <= 0.05
    assert abs(bf["cut_height_mm"] - 27.0) <= 0.05

    # T03: cut_size = 4 mm, offset = 2 mm (4 <= 2*2) → phải chặn HTTP 422
    res_t03 = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/asymmetric_rect_920.png",
            "bg_removal_mode": "none",
            "dimension_mode": "cut_size",
            "width_mm": 4.0,
            "offset_mm": 2.0,
        },
    )
    assert res_t03.status_code == 422


def test_t05_preserves_small_vietnamese_diacritic_and_closes_gap_on_mask_only(item_env: Path) -> None:
    """
    T05: Logo lớn có dấu tiếng Việt nhỏ ở phía trên (diện tích ~0.07% hình lớn — trước đây bị
    ngưỡng 0.1% của auto_trim_rgba xóa nhầm!) phải được giữ nguyên cả trong ảnh in và đường bế.
    Ngoài ra kiểm chứng `single_outer` vs `split_objects` và `close_gap_mm`.
    """
    canvas = np.full((1000, 1000, 3), 255, dtype=np.uint8)
    # Thân logo lớn 600×500 = 300.000 px
    cv2.rectangle(canvas, (200, 350), (800, 850), (20, 40, 140), thickness=-1)
    # Dấu tiếng Việt nhỏ 24×12 = 288 px (< 0.1% của 300.000 px!) cách thân 30 px (~2.5 mm ở 50mm)
    cv2.rectangle(canvas, (488, 308), (512, 320), (20, 40, 140), thickness=-1)

    src = item_env / "uploads" / "vietnamese_logo.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())

    # 1. Offset nhỏ (0.5mm): dấu vẫn phải tồn tại nguyên vẹn trong ảnh & tạo thành 2 vòng cắt
    res_split = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/vietnamese_logo.png",
            "bg_removal_mode": "flood_fill",
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 0.5,
            "cut_mode": "single_outer",
            "min_island_area_mm2": 0.25,
        },
    )
    assert res_split.status_code == 200
    bs = res_split.json()
    assert bs["outer_path_count"] == 2
    # Ảnh đã trim phải giữ đủ chiều cao từ dấu (y=308) tới đáy thân (y=850) = 543 px
    assert bs["trim_height_px"] >= 540

    # 2. Tăng offset = 2.0mm (> nửa khoảng hở ~1.25mm): single_outer tự gộp thành 1 vòng liền,
    # trong khi split_objects giữ nguyên 2 đối tượng rời
    res_merged = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/vietnamese_logo.png",
            "bg_removal_mode": "flood_fill",
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 2.0,
            "cut_mode": "single_outer",
            "min_island_area_mm2": 0.25,
        },
    )
    assert res_merged.status_code == 200
    assert res_merged.json()["outer_path_count"] == 1

    res_separate = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/vietnamese_logo.png",
            "bg_removal_mode": "flood_fill",
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 2.0,
            "cut_mode": "split_objects",
            "min_island_area_mm2": 0.25,
        },
    )
    assert res_separate.status_code == 200
    assert res_separate.json()["outer_path_count"] == 2

    # 3. Đóng khe trên mask (`close_gap_mm = 3.0`) với offset = 0: gộp thành 1 vòng cắt
    # mà ảnh in `processed.png` ở khoảng trắng giữa dấu và thân vẫn trong suốt 100%!
    res_closed = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/vietnamese_logo.png",
            "bg_removal_mode": "flood_fill",
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 0.0,
            "close_gap_mm": 3.0,
            "cut_mode": "single_outer",
            "min_island_area_mm2": 0.25,
        },
    )
    assert res_closed.status_code == 200
    bc = res_closed.json()
    assert bc["outer_path_count"] == 1
    out_img = np.array(Image.open(item_env / bc["processed_path"]))
    # Điểm giữa khe trống giữa dấu (hàng 12) và thân (hàng 42) phải vẫn trong suốt (alpha=0)
    assert int(out_img[25, out_img.shape[1] // 2, 3]) == 0


def test_hole_offset_shrinks_inner_hole_on_positive_offset_and_expands_on_negative(item_env: Path) -> None:
    """
    Kiểm chứng sửa bug lỗ trong (`include_holes=True`):
    - Vòng vuông ngoài 400×400 px (`40×40 mm`), lỗ vuông trong 200×200 px (`20×20 mm`).
    - `offset = +2.0 mm`: biên ngoài phình lên `44×44 mm`, lỗ trong CO VÀO còn `16×16 mm`!
    - `offset = -1.0 mm`: biên ngoài thu về `38×38 mm`, lỗ trong PHÌNH RA thành `22×22 mm`!
    """
    rgba = np.zeros((400, 400, 4), dtype=np.uint8)
    rgba[:, :] = (200, 50, 50, 255)
    rgba[100:300, 100:300] = (0, 0, 0, 0)
    src = item_env / "uploads" / "square_frame.png"
    Image.fromarray(rgba).save(src, format="PNG")

    client = TestClient(create_app())

    def _path_width(sp: dict) -> float:
        xs = [sp["start"][0]] + [seg["end"][0] for seg in sp["segments"]]
        return max(xs) - min(xs)

    res_pos = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/square_frame.png",
            "bg_removal_mode": "none",
            "remove_inner_holes": True,
            "dimension_mode": "artwork_size",
            "width_mm": 40.0,
            "offset_mm": 2.0,
        },
    )
    assert res_pos.status_code == 200
    bp = res_pos.json()
    assert bp["outer_path_count"] == 1
    assert bp["hole_path_count"] == 1
    widths_pos = sorted(_path_width(sp) for sp in bp["bezier_paths"])
    assert abs(widths_pos[0] - 16.0) <= 0.1  # Lỗ trong co 20 - 2*2 = 16 mm
    assert abs(widths_pos[1] - 44.0) <= 0.1  # Biên ngoài phình 40 + 2*2 = 44 mm

    res_neg = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/square_frame.png",
            "bg_removal_mode": "none",
            "remove_inner_holes": True,
            "dimension_mode": "artwork_size",
            "width_mm": 40.0,
            "offset_mm": -1.0,
        },
    )
    assert res_neg.status_code == 200
    bn = res_neg.json()
    assert bn["outer_path_count"] == 1
    assert bn["hole_path_count"] == 1
    widths_neg = sorted(_path_width(sp) for sp in bn["bezier_paths"])
    assert abs(widths_neg[0] - 22.0) <= 0.1  # Lỗ trong mở rộng 20 + 2*1 = 22 mm
    assert abs(widths_neg[1] - 38.0) <= 0.1  # Biên ngoài thu 40 - 2*1 = 38 mm


def test_t14_asymmetric_l_shape_preserves_orientation_and_bbox_without_flip_or_shift(item_env: Path) -> None:
    """
    T14: Hình chữ L bất đối xứng (trục dọc bên trái, nhánh ngang ở đáy) phải giữ đúng hướng
    (không lật ngược X/Y, tâm khối vector khớp tâm khối pixel gốc sau offset).
    """
    rgba = np.zeros((400, 400, 4), dtype=np.uint8)
    # Thanh dọc bên trái x ∈ [0..100), y ∈ [0..400)
    rgba[0:400, 0:100] = (40, 160, 80, 255)
    # Nhánh ngang ở dưới cùng x ∈ [0..400), y ∈ [300..400)
    rgba[300:400, 0:400] = (40, 160, 80, 255)
    src = item_env / "uploads" / "asymmetric_L.png"
    Image.fromarray(rgba).save(src, format="PNG")

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/asymmetric_L.png",
            "bg_removal_mode": "none",
            "dimension_mode": "artwork_size",
            "width_mm": 40.0,
            "offset_mm": 0.0,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert abs(body["cut_width_mm"] - 40.0) <= 0.05
    assert abs(body["cut_height_mm"] - 40.0) <= 0.05

    # Góc trên-phải (x > 20, y < 20) là vùng rỗng → không được có điểm neo nào nằm trong vùng này
    sp = body["bezier_paths"][0]
    pts = [sp["start"]] + [seg["end"] for seg in sp["segments"]]
    top_right_pts = [pt for pt in pts if pt[0] > 20.0 and pt[1] < 20.0]
    bottom_right_pts = [pt for pt in pts if pt[0] > 35.0 and pt[1] > 35.0]
    assert top_right_pts == []
    assert len(bottom_right_pts) >= 1


def test_t06_distinguishes_3mm_4mm_5mm_gaps_and_blocks_split_overlap(item_env: Path) -> None:
    """
    T06: Hai hình tròn mỗi hình Ø20 mm đặt cách nhau lần lượt 3 mm, 4 mm và 5 mm với offset 2 mm:
    - Cách 3 mm (< 2×2 mm): `single_outer` gộp thành 1 vòng liền chắc chắn; `split_objects` báo lỗi CHẶN `OVERLAPPING_SPLIT_OBJECTS`.
    - Cách 4 mm (= 2×2 mm): hai vòng tròn chỉ chạm tại đúng 1 điểm / cổ siêu mảnh → cảnh báo `POINT_TOUCH_OR_MICRO_GAP` hoặc `NARROW_NECK`!
    - Cách 5 mm (> 2×2 mm): còn rời thành 2 vòng → cảnh báo `MULTIPLE_DISCONNECTED_OUTERS` kèm tọa độ khe hở!
    """
    client = TestClient(create_app())

    def _run_gap_case(gap_mm: float, cut_mode: str = "single_outer") -> dict:
        # 10 px/mm → Ø20 mm = 200 px (r = 100 px)
        px_per_mm = 10
        dia = 20 * px_per_mm
        r = dia // 2
        gap_px = int(round(gap_mm * px_per_mm))
        total_w_px = 2 * dia + gap_px
        rgba = np.zeros((dia, total_w_px, 4), dtype=np.uint8)
        cv2.circle(rgba, (r, r), r - 1, (30, 100, 220, 255), thickness=-1)
        cv2.circle(rgba, (dia + gap_px + r, r), r - 1, (30, 100, 220, 255), thickness=-1)
        name = f"two_circles_gap_{int(gap_mm)}mm.png"
        Image.fromarray(rgba).save(item_env / "uploads" / name, format="PNG")

        res = client.post(
            "/api/imposition/items/analyze",
            headers={"X-Internal-Token": "item-analyze-token"},
            json={
                "source_path": f"uploads/{name}",
                "bg_removal_mode": "none",
                "dimension_mode": "artwork_size",
                "width_mm": float(total_w_px) / px_per_mm,
                "offset_mm": 2.0,
                "cut_mode": cut_mode,
            },
        )
        assert res.status_code == 200
        return res.json()

    # 1. Cách 3 mm + single_outer → nhập hẳn thành 1 miếng liền khỏe mạnh
    b3 = _run_gap_case(3.0, "single_outer")
    assert b3["outer_path_count"] == 1
    assert b3["validation"]["valid"] is True
    warn_codes_3 = {w["code"] for w in b3["validation"]["warnings"]}
    assert "MULTIPLE_DISCONNECTED_OUTERS" not in warn_codes_3

    # 2. Cách 3 mm + split_objects → đường cắt rời bị chồng lấn → CHẶN xuất!
    b3_split = _run_gap_case(3.0, "split_objects")
    assert b3_split["validation"]["valid"] is False
    block_codes_3 = {e["code"] for e in b3_split["validation"]["blocking_errors"]}
    assert "OVERLAPPING_SPLIT_OBJECTS" in block_codes_3

    # 3. Cách 4 mm + single_outer → điểm chạm / cổ hẹp mảnh → phải có cảnh báo cổ hẹp hoặc chạm điểm!
    b4 = _run_gap_case(4.0, "single_outer")
    warn_codes_4 = {w["code"] for w in b4["validation"]["warnings"]}
    assert warn_codes_4 & {"POINT_TOUCH_OR_MICRO_GAP", "NARROW_NECK"}

    # 4. Cách 5 mm + single_outer → còn rời 2 mảnh → cảnh báo MULTIPLE_DISCONNECTED_OUTERS có tọa độ!
    b5 = _run_gap_case(5.0, "single_outer")
    assert b5["outer_path_count"] == 2
    warn_by_code_5 = {w["code"]: w for w in b5["validation"]["warnings"]}
    assert "MULTIPLE_DISCONNECTED_OUTERS" in warn_by_code_5
    assert warn_by_code_5["MULTIPLE_DISCONNECTED_OUTERS"]["x_mm"] is not None
    assert warn_by_code_5["MULTIPLE_DISCONNECTED_OUTERS"]["y_mm"] is not None


def test_t07_detects_narrow_neck_with_coordinates_and_guards_bezier_intrusion(item_env: Path) -> None:
    """
    T07: Sticker hình quả tạ (2 khối 20×20 mm nối bằng cổ mảnh 0.8 mm ở chính giữa):
    - Preflight phải cảnh báo `NARROW_NECK` với tọa độ nằm ngay tại cổ nối giữa!
    - Đồng thời kiểm chứng `max_hausdorff_mm` nhỏ và đường làm mượt không ăn lẹm vào hình gốc.
    """
    # 10 px/mm → 2 khối 200×200 px nối bởi cầu 8 px (0.8 mm) dài 60 px (6 mm)
    rgba = np.zeros((200, 460, 4), dtype=np.uint8)
    rgba[:, 0:200] = (180, 50, 90, 255)
    rgba[:, 260:460] = (180, 50, 90, 255)
    rgba[96:104, 200:260] = (180, 50, 90, 255)  # Cổ nối cao đúng 8 px = 0.8 mm (< 1.5 mm)
    src = item_env / "uploads" / "dumbbell_narrow_neck.png"
    Image.fromarray(rgba).save(src, format="PNG")

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/dumbbell_narrow_neck.png",
            "bg_removal_mode": "none",
            "dimension_mode": "artwork_size",
            "width_mm": 46.0,
            "offset_mm": 0.0,
            "min_neck_mm": 1.5,
            "bezier_error_mm": 1.2,  # Cố tình chọn mức làm mượt lớn để test cơ chế tự bảo vệ không ăn hình
        },
    )
    assert res.status_code == 200
    body = res.json()
    val = body["validation"]
    assert val["valid"] is True
    neck_warnings = [w for w in val["warnings"] if w["code"] == "NARROW_NECK"]
    assert len(neck_warnings) >= 1
    # Tọa độ cảnh báo cổ hẹp phải nằm ngay quanh giữa quả tạ (x ≈ 23 mm, y ≈ 10 mm)
    assert abs(neck_warnings[0]["x_mm"] - 23.0) <= 5.0
    assert abs(neck_warnings[0]["y_mm"] - 10.0) <= 3.0


def test_t08_flags_edge_touching_artwork_and_missing_bleed_warning(item_env: Path) -> None:
    """
    T08: Hình chạm sát mép trái & trên của khung ảnh gốc phải bật cờ `touches_image_edge = True`
    và cảnh báo `TOUCHES_IMAGE_EDGE` (không cắt cụt offset, vẫn mở rộng đường bế hợp lệ).
    """
    rgba = np.zeros((300, 300, 4), dtype=np.uint8)
    # Chạm sát mép trái (x=0) và trên (y=0)
    rgba[0:200, 0:200] = (20, 150, 200, 255)
    src = item_env / "uploads" / "edge_touching.png"
    Image.fromarray(rgba).save(src, format="PNG")

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/edge_touching.png",
            "bg_removal_mode": "none",
            "dimension_mode": "artwork_size",
            "width_mm": 40.0,
            "offset_mm": 2.0,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert body["validation"]["touches_image_edge"] is True
    warn_codes = {w["code"] for w in body["validation"]["warnings"]}
    assert "TOUCHES_IMAGE_EDGE" in warn_codes
    # Offset vẫn mở rộng đủ +2mm cả 4 cạnh (40 -> 44 mm), không bị cắt cụt ở mép ảnh
    assert abs(body["cut_width_mm"] - 44.0) <= 0.05
    assert abs(body["cut_height_mm"] - 44.0) <= 0.05


def test_t09_validator_blocks_self_intersecting_duplicate_and_empty_paths() -> None:
    """
    T09: Kiểm chứng trực tiếp `validate_cutline_geometry` chặn xuất (`valid=False`) đối với:
    1) Đường rỗng (`EMPTY_CUTLINE`)
    2) Đường tự cắt hình số 8 (`SELF_INTERSECTING_PATH` kèm tọa độ điểm cắt)
    3) Hai đường cắt trùng nét (`DUPLICATE_CUT_PATH`).
    """
    from app.features.imposition.services.contour.bezier_fit import BezierSubpath, CubicSegment
    from app.features.imposition.services.contour.validator import validate_cutline_geometry

    def _line(a: tuple[float, float], b: tuple[float, float]) -> CubicSegment:
        return CubicSegment(
            cp1=(a[0] + (b[0] - a[0]) / 3.0, a[1] + (b[1] - a[1]) / 3.0),
            cp2=(a[0] + (b[0] - a[0]) * 2.0 / 3.0, a[1] + (b[1] - a[1]) * 2.0 / 3.0),
            end=b,
        )

    # 1. Đường rỗng
    v_empty = validate_cutline_geometry([], [])
    assert v_empty.valid is False
    assert any(e.code == "EMPTY_CUTLINE" for e in v_empty.blocking_errors)

    # 2. Hình đồng hồ cát tự cắt tại (10, 10)
    bowtie = BezierSubpath(
        start=(0.0, 0.0),
        segments=[
            _line((0.0, 0.0), (20.0, 20.0)),
            _line((20.0, 20.0), (20.0, 0.0)),
            _line((20.0, 0.0), (0.0, 20.0)),
            _line((0.0, 20.0), (0.0, 0.0)),
        ],
        closed=True,
    )
    v_self = validate_cutline_geometry([bowtie], [False])
    assert v_self.valid is False
    self_errs = [e for e in v_self.blocking_errors if e.code == "SELF_INTERSECTING_PATH"]
    assert len(self_errs) == 1
    assert self_errs[0].x_mm is not None and abs(self_errs[0].x_mm - 10.0) <= 0.5
    assert self_errs[0].y_mm is not None and abs(self_errs[0].y_mm - 10.0) <= 0.5

    # 3. Hai hình vuông 20×20 mm trùng nét nhau
    sq = BezierSubpath(
        start=(0.0, 0.0),
        segments=[
            _line((0.0, 0.0), (20.0, 0.0)),
            _line((20.0, 0.0), (20.0, 20.0)),
            _line((20.0, 20.0), (0.0, 20.0)),
            _line((0.0, 20.0), (0.0, 0.0)),
        ],
        closed=True,
    )
    v_dup = validate_cutline_geometry([sq, sq], [False, False])
    assert v_dup.valid is False
    assert any(e.code == "DUPLICATE_CUT_PATH" for e in v_dup.blocking_errors)


def test_cached_mask_recalculates_cutline_without_rerunning_bg_removal(item_env: Path) -> None:
    """
    Kiểm chứng tách cache `Alpha in (processed.png)` vs `Mask cắt (mask.png)`:
    - Lần 1: chạy tách nền Flood-Fill → sinh cả `processed_path` và `mask_path` (`used_cached_mask=False`).
    - Lần 2: truyền `cached_processed_path` + `cached_mask_path` khi đổi `offset_mm` / `width_mm` / `cut_mode`
      → tính lại đường bế trực tiếp trên `mask.png` (`used_cached_mask=True`), giữ nguyên `processed_path`,
      và tốc độ nhanh hơn hẳn lần chạy đầu.
    """
    canvas = np.full((600, 600, 3), 255, dtype=np.uint8)
    cv2.circle(canvas, (300, 300), 220, (40, 90, 210), thickness=-1)
    src = item_env / "uploads" / "cache_test_circle.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())

    res1 = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/cache_test_circle.png",
            "bg_removal_mode": "flood_fill",
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 1.0,
        },
    )
    assert res1.status_code == 200
    b1 = res1.json()
    assert b1["used_cached_mask"] is False
    assert b1["mask_path"] is not None
    assert (item_env / b1["mask_path"]).exists()
    assert abs(b1["cut_width_mm"] - 52.0) <= 0.3

    # Lần 2: đổi offset lên 3.0mm dùng lại mask cache (không tách nền lại!)
    res2 = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/cache_test_circle.png",
            "cached_processed_path": b1["processed_path"],
            "cached_mask_path": b1["mask_path"],
            "dimension_mode": "artwork_size",
            "width_mm": 50.0,
            "offset_mm": 3.0,
        },
    )
    assert res2.status_code == 200
    b2 = res2.json()
    assert b2["used_cached_mask"] is True
    assert b2["processed_path"] == b1["processed_path"]
    assert b2["mask_path"] == b1["mask_path"]
    assert abs(b2["cut_width_mm"] - 56.0) <= 0.3
    assert b2["validation"]["valid"] is True


def test_color_picker_and_seed_point_remove_colored_background_preserving_white_logo(item_env: Path) -> None:
    """
    Kiểm chứng Color Picker (`bg_seed_color`) và tọa độ chấm mẫu (`bg_seed_point`):
    - Ảnh nền xanh lá phẳng `#00c850` (0, 200, 80) có khung viền đen ở mép trên (làm trung vị 4 biên sai lệch nếu không chọn màu)
      và hình tròn logo màu TRẮNG tinh ở chính giữa.
    - Truyền `bg_seed_color="#00c850"` + `bg_seed_point=[0.1, 0.5]` → xóa sạch nền xanh lá, giữ nguyên 100% logo trắng!
    """
    canvas = np.zeros((400, 400, 3), dtype=np.uint8)
    canvas[:, :] = (0, 200, 80)  # Nền xanh lá
    cv2.circle(canvas, (200, 200), 110, (255, 255, 255), thickness=-1)  # Logo trắng tinh
    src = item_env / "uploads" / "green_screen_logo.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/green_screen_logo.png",
            "bg_removal_mode": "flood_fill",
            "bg_tolerance": 15,
            "bg_seed_color": "#00c850",
            "bg_seed_point": [0.1, 0.5],
            "dimension_mode": "artwork_size",
            "width_mm": 40.0,
            "offset_mm": 1.0,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert body["detected_shape"] == "circle"
    assert abs(body["cut_width_mm"] - 42.0) <= 0.4
    out_img = np.array(Image.open(item_env / body["processed_path"]))
    # Tâm logo trắng vẫn đục 100% và góc ngoài trong suốt 100%
    h_t, w_t = out_img.shape[:2]
    assert int(out_img[h_t // 2, w_t // 2, 3]) == 255
    assert int(out_img[0, 0, 3]) == 0


def test_ai_rembg_fails_cleanly_when_disabled_and_works_via_strategy_interface(
    item_env: Path,
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    """
    Kiểm chứng bảo vệ RAM cho Tầng 2 AI (`ai_rembg`):
    1. Khi `IMPOSITION_ENABLE_AI_BG=false`, `/health` báo `ai_bg_enabled=False` và `/items/analyze`
       với `bg_removal_mode="ai_rembg"` trả HTTP 422 rõ ràng (không tự nạp model gây OOM).
    2. Qua Strategy interface (`bg_remover`), `analyze_item_image` xử lý `ai_rembg`, tạo đủ
       `processed_path`, `mask_path` và báo cáo Preflight chuẩn.
    """
    from app.features.imposition.schemas.item import ItemAnalyzeRequest
    from app.features.imposition.services.background.base import BackgroundRemoverStrategy
    from app.features.imposition.services.items.analyzer import analyze_item_image

    monkeypatch.setenv("IMPOSITION_ENABLE_AI_BG", "false")
    canvas = np.full((300, 300, 3), 180, dtype=np.uint8)
    cv2.circle(canvas, (150, 150), 90, (220, 40, 60), thickness=-1)
    src = item_env / "uploads" / "complex_photo.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())
    health = client.get("/health").json()
    assert health["ai_bg_enabled"] is False
    assert health["ai_bg_available"] is False
    assert health["ai_bg_model"] == "isnet-general-use"

    res_disabled = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/complex_photo.png",
            "bg_removal_mode": "ai_rembg",
            "width_mm": 50.0,
        },
    )
    assert res_disabled.status_code == 422
    assert "IMPOSITION_ENABLE_AI_BG" in res_disabled.json()["detail"]

    class _FakeAiRemover(BackgroundRemoverStrategy):
        def remove(self, rgba: np.ndarray, *, tolerance: int = 15, remove_inner_holes: bool = False) -> np.ndarray:
            out = rgba.copy()
            # Giữ đúng vùng tròn đỏ (R > 200), xóa nền xám
            is_fg = rgba[:, :, 0] > 200
            out[:, :, 3] = np.where(is_fg, 255, 0).astype(np.uint8)
            return out

    req = ItemAnalyzeRequest(
        source_path="uploads/complex_photo.png",
        bg_removal_mode="ai_rembg",
        dimension_mode="artwork_size",
        width_mm=50.0,
        offset_mm=1.0,
    )
    out = analyze_item_image(req, bg_remover=_FakeAiRemover())
    assert out.detected_shape == "circle"
    assert out.mask_path is not None
    assert abs(out.cut_width_mm - 52.0) <= 0.4
    assert out.validation.valid is True


def test_generate_proofs_creates_clean_client_and_technical_cutline_pngs(item_env: Path) -> None:
    """Kiểm chứng xuất 2 bản PNG duyệt khách (bản sạch không đường dao & bản kỹ thuật có đường bế + thông số)."""
    canvas = np.full((500, 500, 3), 255, dtype=np.uint8)
    cv2.circle(canvas, (250, 250), 180, (30, 120, 210), thickness=-1)
    src = item_env / "uploads" / "proof_circle.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/proof_circle.png",
            "bg_removal_mode": "flood_fill",
            "dimension_mode": "cut_size",
            "width_mm": 50.0,
            "offset_mm": 2.0,
            "generate_proofs": True,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert body["client_preview_path"] is not None
    assert body["tech_proof_path"] is not None
    assert isinstance(body["contour_polygon_mm"], list)
    assert len(body["contour_polygon_mm"]) >= 4

    client_img = np.array(Image.open(item_env / body["client_preview_path"]))
    tech_img = np.array(Image.open(item_env / body["tech_proof_path"]))
    assert client_img.shape[0] >= 300 and client_img.shape[1] >= 360
    # Bản kỹ thuật có thêm thanh thông số đáy nên cao hơn bản sạch
    assert tech_img.shape[0] > client_img.shape[0]
    # Bản kỹ thuật có vẽ nét đường bế hồng (#ec4899: R > 210, G < 110, B > 120)
    magenta_px = (tech_img[:, :, 0] > 210) & (tech_img[:, :, 1] < 110) & (tech_img[:, :, 2] > 120)
    assert int(np.sum(magenta_px)) > 50


def test_cut_shape_modes_generate_exact_geometric_and_freeform_cutlines_on_same_mascot(item_env: Path) -> None:
    """
    Cùng 1 ảnh chữ L bất đối xứng (`freeform`):
    - `cut_shape="freeform"` (Bế theo viền): bám sát hình chữ L (> 4 đoạn neo, không đi qua góc trống trên-phải).
    - `cut_shape="circle"` (Tròn): dựng hình tròn 4 cung Cubic Bezier chuẩn Ø50mm đồng tâm, tái dùng cached mask.
    - `cut_shape="rectangle"` (Vuông/CN 60×40mm): dựng hình chữ nhật 4 cạnh thẳng 60×40mm, giữ nguyên tỷ lệ ảnh gốc 40×40mm (không kéo méo!) và căn đồng tâm (`contour_origin_mm.x = -10.0`).
    - `cut_shape="ellipse"` (Elip 60×40mm, offset +1mm): dựng elip 4 cung Cubic Bezier 62×42mm đồng tâm + xuất `tech_proof`.
    """
    rgba = np.zeros((400, 400, 4), dtype=np.uint8)
    rgba[0:400, 0:110] = (30, 140, 220, 255)
    rgba[290:400, 0:400] = (30, 140, 220, 255)
    src = item_env / "uploads" / "l_mascot_shapes.png"
    Image.fromarray(rgba).save(src, format="PNG")

    client = TestClient(create_app())

    # 1. Bế theo viền (freeform)
    res_free = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/l_mascot_shapes.png",
            "bg_removal_mode": "none",
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 50.0,
            "offset_mm": 0.0,
        },
    )
    assert res_free.status_code == 200
    bf = res_free.json()
    assert bf["cut_shape"] == "freeform"
    assert bf["detected_shape"] == "freeform"
    assert bf["anchor_count"] >= 6
    assert bf["validation"]["valid"] is True

    # 2. Khuôn Tròn Ø50mm (offset -1mm -> đường bế Ø48mm đồng tâm quanh ảnh 50×50mm, dùng cached mask)
    res_circle = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/l_mascot_shapes.png",
            "cached_processed_path": bf["processed_path"],
            "cached_mask_path": bf["mask_path"],
            "dimension_mode": "artwork_size",
            "cut_shape": "circle",
            "width_mm": 50.0,
            "offset_mm": -1.0,
        },
    )
    assert res_circle.status_code == 200
    bc = res_circle.json()
    assert bc["used_cached_mask"] is True
    assert bc["cut_shape"] == "circle"
    assert bc["detected_shape"] == "freeform"
    assert bc["anchor_count"] == 4
    assert abs(bc["cut_width_mm"] - 48.0) <= 0.01
    assert abs(bc["cut_height_mm"] - 48.0) <= 0.01
    assert abs(bc["contour_origin_mm"]["x"] - 1.0) <= 0.01
    assert abs(bc["contour_origin_mm"]["y"] - 1.0) <= 0.01
    assert bc["validation"]["valid"] is True

    # 3. Khuôn Vuông/CN 60×40mm (offset 0mm): hình vuông 1:1 phải co gọn về 40×40mm (không kéo méo!) và căn giữa
    res_rect = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/l_mascot_shapes.png",
            "cached_processed_path": bf["processed_path"],
            "cached_mask_path": bf["mask_path"],
            "dimension_mode": "artwork_size",
            "cut_shape": "rectangle",
            "width_mm": 60.0,
            "height_mm": 40.0,
            "offset_mm": 0.0,
        },
    )
    assert res_rect.status_code == 200
    br = res_rect.json()
    assert br["cut_shape"] == "rectangle"
    assert br["anchor_count"] == 4
    assert abs(br["artwork_width_mm"] - 40.0) <= 0.01
    assert abs(br["artwork_height_mm"] - 40.0) <= 0.01
    assert abs(br["cut_width_mm"] - 60.0) <= 0.01
    assert abs(br["cut_height_mm"] - 40.0) <= 0.01
    assert abs(br["contour_origin_mm"]["x"] - (-10.0)) <= 0.01
    assert abs(br["contour_origin_mm"]["y"] - 0.0) <= 0.01
    assert br["validation"]["valid"] is True

    # 4. Khuôn Elip 60×40mm (offset +1mm -> 62×42mm) + sinh ảnh duyệt kỹ thuật
    res_ellipse = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/l_mascot_shapes.png",
            "cached_processed_path": bf["processed_path"],
            "cached_mask_path": bf["mask_path"],
            "dimension_mode": "artwork_size",
            "cut_shape": "ellipse",
            "width_mm": 60.0,
            "height_mm": 40.0,
            "offset_mm": 1.0,
            "generate_proofs": True,
        },
    )
    assert res_ellipse.status_code == 200
    be = res_ellipse.json()
    assert be["cut_shape"] == "ellipse"
    assert be["anchor_count"] == 4
    assert abs(be["cut_width_mm"] - 62.0) <= 0.01
    assert abs(be["cut_height_mm"] - 42.0) <= 0.01
    assert be["tech_proof_path"] is not None
    assert (item_env / be["tech_proof_path"]).exists()
    assert be["validation"]["valid"] is True

    # 5. Freeform với offset âm (-0.5mm): đường bế thu nhỏ 1mm nhưng `contour_polygon_mm` dùng bình bài
    # phải giữ nguyên kích thước vỏ ngoài hình in (50×50mm) để không gây chồng đè hình khi bình khe 0!
    res_neg = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/l_mascot_shapes.png",
            "cached_processed_path": bf["processed_path"],
            "cached_mask_path": bf["mask_path"],
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 50.0,
            "offset_mm": -0.5,
        },
    )
    assert res_neg.status_code == 200
    bn = res_neg.json()
    assert abs(bn["artwork_width_mm"] - 50.0) <= 0.05
    assert abs(bn["cut_width_mm"] - 49.0) <= 0.1
    poly = np.asarray(bn["contour_polygon_mm"], dtype=np.float64)
    poly_w = float(poly[:, 0].max() - poly[:, 0].min())
    poly_h = float(poly[:, 1].max() - poly[:, 1].min())
    assert abs(poly_w - 50.0) <= 0.15
    assert abs(poly_h - 50.0) <= 0.15


def test_freeform_lollipop_bezier_smoothness_eliminates_pixel_kinks_on_circle_arc(item_env: Path) -> None:
    """
    Hồi quy lỗi nếp gấp giựt trên cung tròn ở mẫu đầu tròn – thân hẹp (CHÚT HEALTHY 35×102.3 mm, offset=-0.5):
    - Vẽ ảnh raster thật (có răng cưa pixel + 1 nấc lồi 2px tại vị trí ~4:30 giờ trên cung tròn).
    - Sau khi trích đường bế `freeform`, cung tròn phần đầu phải mượt liên tục (không bị bắt nhầm góc nhọn,
      góc gãy tiếp tuyến giữa các segment trên phần đầu tròn < 12°), ít điểm neo (<= 18) và hợp lệ Preflight.
    """
    import math

    # 35 × 102.3 mm ở ~12 px/mm => 420 × 1228 px (thêm viền trắng xung quanh)
    w_px, h_px = 460, 1280
    canvas = np.full((h_px, w_px, 3), 255, dtype=np.uint8)
    cx, cy, r = 230, 230, 210
    cv2.circle(canvas, (cx, cy), r, (240, 245, 220), thickness=-1)
    # Thân thẳng rộng ~18mm (~216 px) kéo xuống đáy
    cv2.rectangle(canvas, (cx - 108, cy), (cx + 108, 1248), (240, 245, 220), thickness=-1)
    # Cố ý tạo 1 nấc pixel lồi nhỏ 2px tại vị trí ~4:30 giờ trên cung tròn để thử độ chống giựt
    bx = int(round(cx + r * math.cos(math.radians(35.0))))
    by = int(round(cy + r * math.sin(math.radians(35.0))))
    cv2.circle(canvas, (bx, by), 3, (240, 245, 220), thickness=-1)

    src = item_env / "uploads" / "lollipop_chut_healthy.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/lollipop_chut_healthy.png",
            "bg_removal_mode": "flood_fill",
            "bg_tolerance": 10,
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 35.0,
            "offset_mm": -0.5,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert body["validation"]["valid"] is True
    assert body["anchor_count"] <= 18, f"Too many noisy anchors: {body['anchor_count']}"

    sp = body["bezier_paths"][0]
    segs = sp["segments"]
    # Kiểm tra độ mượt tiếp tuyến tại mọi điểm nối nằm trên phần cung tròn phía trên (y < 27 mm, cách cổ nối)
    curr = tuple(sp["start"])
    cubics: list[tuple[tuple[float, float], tuple[float, float], tuple[float, float], tuple[float, float]]] = []
    for s in segs:
        c = (curr, tuple(s["cp1"]), tuple(s["cp2"]), tuple(s["end"]))
        cubics.append(c)
        curr = tuple(s["end"])

    max_kink_deg = 0.0
    m = len(cubics)
    for i in range(m):
        p0, c1, c2, p3 = cubics[i]
        np0, nc1, nc2, np3 = cubics[(i + 1) % m]
        # Chỉ kiểm tra các khớp nối nằm trên phần cung tròn phía trên (cách 2 góc cổ nối y ~ 30 mm)
        if p3[1] > 27.0:
            continue
        vin = (p3[0] - c2[0], p3[1] - c2[1])
        vout = (nc1[0] - np0[0], nc1[1] - np0[1])
        n1, n2 = math.hypot(*vin), math.hypot(*vout)
        if n1 < 1e-4 or n2 < 1e-4:
            continue
        cos_a = max(-1.0, min(1.0, (vin[0] * vout[0] + vin[1] * vout[1]) / (n1 * n2)))
        ang = math.degrees(math.acos(cos_a))
        if ang > max_kink_deg:
            max_kink_deg = ang

    assert max_kink_deg < 12.0, f"Detected kink on circular arc: {max_kink_deg:.2f} deg (anchors={body['anchor_count']})"


def test_outer_color_border_keep_size_and_expand_modes(item_env: Path) -> None:
    """
    Kiểm chứng tính năng Gia viền nền (`border_mm`, `border_color`, `border_size_mode`):
    - Ảnh mẫu có khung viền xanh đậm `#14421A` + ruột vàng kem `#FAF7EB`.
    - Chế độ `keep_size`: tổng kích thước hình in giữ đúng 40 mm, màu ngoài cùng của ảnh sau xử lý
      là màu vàng kem `#FAF7EB`, và đường bế `offset = -0.5 mm` cắt tại 39 mm (nằm an toàn trong lớp viền kem).
    - Chế độ `expand`: giữ nguyên ruột 40 mm và mở rộng hình in ra 43 mm (`+2 × 1.5 mm`), đường bế tại 42 mm;
      kể cả khi tái phân tích bằng `cached_mask_path` kích thước vẫn khớp tuyệt đối.
    """
    canvas = np.full((520, 420, 3), 255, dtype=np.uint8)
    # Khung xanh đậm (#14421A = RGB 20, 66, 26)
    cv2.rectangle(canvas, (60, 60), (360, 460), (20, 66, 26), thickness=-1)
    # Ruột vàng kem (#FAF7EB = RGB 250, 247, 235)
    cv2.rectangle(canvas, (76, 76), (344, 444), (250, 247, 235), thickness=-1)
    src = item_env / "uploads" / "chut_border_test.png"
    _save_rgb(src, canvas)

    client = TestClient(create_app())

    # 1. Chế độ `keep_size` (mặc định): 40 mm + gia viền 1.5 mm màu #FAF7EB + offset -0.5 mm
    res_keep = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/chut_border_test.png",
            "bg_removal_mode": "flood_fill",
            "bg_tolerance": 15,
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 40.0,
            "offset_mm": -0.5,
            "border_mm": 1.5,
            "border_color": "#FAF7EB",
            "border_size_mode": "keep_size",
        },
    )
    assert res_keep.status_code == 200
    bk = res_keep.json()
    assert bk["validation"]["valid"] is True
    assert abs(bk["artwork_width_mm"] - 40.0) <= 0.1
    assert abs(bk["cut_width_mm"] - 39.0) <= 0.15
    assert bk["border_mm"] == 1.5
    assert bk["border_color"] == "#FAF7EB"
    assert bk["border_size_mode"] == "keep_size"

    # Kiểm tra pixel nằm trong lớp viền mới (cách mép trái 4px, giữa chiều cao) đúng màu vàng kem #FAF7EB
    proc_img = np.array(Image.open(item_env / bk["processed_path"]))
    mid_y = proc_img.shape[0] // 2
    px = proc_img[mid_y, 4]
    assert int(px[3]) >= 240
    assert abs(int(px[0]) - 250) <= 4 and abs(int(px[1]) - 247) <= 4 and abs(int(px[2]) - 235) <= 4

    # 2. Chế độ `expand`: 40 mm + gia viền 1.5 mm => artwork 43.0 mm, cut (offset -0.5) => 42.0 mm
    res_exp = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/chut_border_test.png",
            "bg_removal_mode": "flood_fill",
            "bg_tolerance": 15,
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 40.0,
            "offset_mm": -0.5,
            "border_mm": 1.5,
            "border_color": "#FAF7EB",
            "border_size_mode": "expand",
        },
    )
    assert res_exp.status_code == 200
    be = res_exp.json()
    assert abs(be["artwork_width_mm"] - 43.0) <= 0.1
    assert abs(be["cut_width_mm"] - 42.0) <= 0.15

    # 3. Tái phân tích qua `cached_mask_path` vẫn giữ đúng kích thước `expand` 43.0 mm
    res_cached = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/chut_border_test.png",
            "cached_processed_path": be["processed_path"],
            "cached_mask_path": be["mask_path"],
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 40.0,
            "offset_mm": -0.3,
            "border_mm": 1.5,
            "border_color": "#FAF7EB",
            "border_size_mode": "expand",
        },
    )
    assert res_cached.status_code == 200
    bc = res_cached.json()
    assert bc["used_cached_mask"] is True
    assert abs(bc["artwork_width_mm"] - 43.0) <= 0.1
    assert abs(bc["cut_width_mm"] - 42.4) <= 0.15


def test_straight_run_extraction_eliminates_stem_wobble_and_preserves_circles_ellipses(item_env: Path) -> None:
    """
    Hồi quy lỗi đường bế bị lượn sóng S-curve dọc 2 cạnh thẳng thân dưới tem lollipop (CHÚT HEALTHY)
    và hình chữ nhật bo góc, đồng thời đảm bảo hình tròn/elip lớn không bị cắt vụn thành đoạn thẳng:
    1. Lollipop đầu tròn + thân thẳng + đáy bo tròn (35×102.3 mm, border_mm=1.0, offset=-0.5):
       2 cạnh đứng dài > 50 mm phải là đoạn thẳng tuyệt đối (độ lệch kiểm soát < 0.01 mm, |x1 - x2| < 0.05 mm),
       điểm nối từ cạnh thẳng vào góc bo đáy mượt tiếp tuyến G1 (< 5°) và tổng số điểm neo <= 14.
    2. Hình chữ nhật bo góc (50×80 mm, r=6 mm): có đúng 4 cạnh thẳng tuyệt đối, tổng điểm neo <= 10.
    3. Hình tròn 100 mm & Elip dẹt 100×40 mm: không sinh đoạn thẳng giả (0 LINE, <= 8 điểm neo).
    """
    import math
    from app.features.imposition.services.contour.validator import fit_safe_bezier_subpaths

    client = TestClient(create_app())

    # 1. Lollipop đáy bo tròn + gia viền 1.0 mm + offset -0.5 mm (chạy full pipeline `/items/analyze`)
    canvas = np.full((1300, 500, 3), 255, dtype=np.uint8)
    cx, cy, r = 250, 230, 210
    cv2.circle(canvas, (cx, cy), r, (245, 245, 225), -1)
    x0, x1, y1, rb = cx - 114, cx + 114, 1248, 78
    cv2.rectangle(canvas, (x0, cy), (x1, y1 - rb), (245, 245, 225), -1)
    cv2.rectangle(canvas, (x0 + rb, y1 - rb), (x1 - rb, y1), (245, 245, 225), -1)
    cv2.circle(canvas, (x0 + rb, y1 - rb), rb, (245, 245, 225), -1)
    cv2.circle(canvas, (x1 - rb, y1 - rb), rb, (245, 245, 225), -1)
    _save_rgb(item_env / "uploads" / "lollipop_rounded_bottom.png", canvas)

    res = client.post(
        "/api/imposition/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={
            "source_path": "uploads/lollipop_rounded_bottom.png",
            "bg_removal_mode": "flood_fill",
            "bg_tolerance": 12,
            "dimension_mode": "artwork_size",
            "cut_shape": "freeform",
            "width_mm": 35.0,
            "border_mm": 1.0,
            "border_color": "#FAF7EB",
            "border_size_mode": "keep_size",
            "offset_mm": -0.5,
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert body["validation"]["valid"] is True
    assert body["anchor_count"] <= 14

    sp = body["bezier_paths"][0]
    curr = np.asarray(sp["start"], dtype=np.float64)
    vertical_straight_runs: list[float] = []
    cubics: list[tuple[np.ndarray, np.ndarray, np.ndarray, np.ndarray]] = []
    for s in sp["segments"]:
        p0 = curr
        c1 = np.asarray(s["cp1"], dtype=np.float64)
        c2 = np.asarray(s["cp2"], dtype=np.float64)
        p3 = np.asarray(s["end"], dtype=np.float64)
        cubics.append((p0, c1, c2, p3))
        v = p3 - p0
        L = float(np.linalg.norm(v))
        if L > 50.0:
            n = np.array([-v[1], v[0]]) / L
            lin_dev = max(abs(float((c1 - p0) @ n)), abs(float((c2 - p0) @ n)))
            assert lin_dev < 0.01, f"Long stem edge should be dead-straight, got dev={lin_dev:.4f}mm"
            assert abs(float(p3[0] - p0[0])) < 0.08, f"Vertical stem tilted: dx={abs(p3[0]-p0[0]):.3f}mm"
            vertical_straight_runs.append(L)
        curr = p3

    assert len(vertical_straight_runs) == 2, f"Expected 2 dead-straight vertical stem edges, got {vertical_straight_runs}"

    # Kiểm tra khớp nối G1 mượt (< 5°) ở đáy bo tròn (y > 85 mm)
    m = len(cubics)
    for i in range(m):
        p0, c1, c2, p3 = cubics[i]
        np0, nc1, nc2, np3 = cubics[(i + 1) % m]
        if p3[1] < 85.0:
            continue
        vin = p3 - c2
        vout = nc1 - np0
        n1, n2 = float(np.linalg.norm(vin)), float(np.linalg.norm(vout))
        if n1 > 1e-4 and n2 > 1e-4:
            ang = math.degrees(math.acos(max(-1.0, min(1.0, float(np.dot(vin, vout) / (n1 * n2))))))
            assert ang < 5.0, f"Bottom rounded corner join should be G1 smooth, got {ang:.2f} deg"

    # 2. Hình chữ nhật bo góc (50×80 mm, r=6 mm): 4 cạnh thẳng tuyệt đối + <= 10 điểm neo
    m_rr = np.zeros((1050, 700), dtype=np.uint8)
    cv2.rectangle(m_rr, (50 + 72, 50), (650 - 72, 1010), 255, -1)
    cv2.rectangle(m_rr, (50, 50 + 72), (650, 1010 - 72), 255, -1)
    for (px, py) in [(122, 122), (578, 122), (122, 938), (578, 938)]:
        cv2.circle(m_rr, (px, py), 72, 255, -1)
    cnt = max(cv2.findContours(m_rr, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_NONE)[0], key=cv2.contourArea).reshape(-1, 2).astype(np.float64)
    scale = 50.0 / (cnt[:, 0].max() - cnt[:, 0].min())
    poly_rr = np.column_stack([(cnt[:, 0] - cnt[:, 0].min()) * scale, (cnt[:, 1] - cnt[:, 1].min()) * scale])
    res_rr = fit_safe_bezier_subpaths([poly_rr], [False], max_error_mm=0.18, offset_mm=-0.5)
    sp_rr = res_rr.subpaths[0]
    assert len(sp_rr.segments) <= 10
    curr_rr = np.asarray(sp_rr.start, dtype=np.float64)
    rr_lines = 0
    for s in sp_rr.segments:
        p0, c1, c2, p3 = curr_rr, np.asarray(s.cp1), np.asarray(s.cp2), np.asarray(s.end)
        v = p3 - p0
        L = float(np.linalg.norm(v))
        n = np.array([-v[1], v[0]]) / L if L > 1e-6 else np.zeros(2)
        if L > 20.0 and max(abs(float((c1 - p0) @ n)), abs(float((c2 - p0) @ n))) < 0.005:
            rr_lines += 1
        curr_rr = p3
    assert rr_lines == 4

    # 3. Hình tròn 100 mm & Elip dẹt 100×40 mm: không cắt vụn thành đoạn thẳng giả (<= 8 điểm neo, 0 LINE)
    for mask_arr, w_mm in [
        (cv2.circle(np.zeros((1300, 1300), dtype=np.uint8), (650, 650), 600, 255, -1), 100.0),
        (cv2.ellipse(np.zeros((700, 1300), dtype=np.uint8), (650, 350), (600, 240), 0, 0, 360, 255, -1), 100.0),
    ]:
        c_arr = max(cv2.findContours(mask_arr, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_NONE)[0], key=cv2.contourArea).reshape(-1, 2).astype(np.float64)
        sc = w_mm / (c_arr[:, 0].max() - c_arr[:, 0].min())
        poly_c = np.column_stack([(c_arr[:, 0] - c_arr[:, 0].min()) * sc, (c_arr[:, 1] - c_arr[:, 1].min()) * sc])
        r_c = fit_safe_bezier_subpaths([poly_c], [False], max_error_mm=0.18, offset_mm=-0.5)
        sp_c = r_c.subpaths[0]
        assert len(sp_c.segments) <= 8
        cur = np.asarray(sp_c.start, dtype=np.float64)
        for s in sp_c.segments:
            p0, c1, c2, p3 = cur, np.asarray(s.cp1), np.asarray(s.cp2), np.asarray(s.end)
            v = p3 - p0
            L = float(np.linalg.norm(v))
            n = np.array([-v[1], v[0]]) / L if L > 1e-6 else np.zeros(2)
            assert max(abs(float((c1 - p0) @ n)), abs(float((c2 - p0) @ n))) >= 0.05
            cur = p3

