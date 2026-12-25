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

    monkeypatch.setenv("IMPOSITION_ALLOWED_BASE_DIR", str(jail))
    monkeypatch.setenv("IMPOSITION_ENGINE_TOKEN", "item-analyze-token")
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
        "/items/analyze",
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
        "/items/analyze",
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
        "/items/analyze",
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
        "/items/analyze",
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
        "/items/analyze",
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
        "/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={"source_path": "uploads/star.png", "width_mm": 50.0},
    )
    assert res_star.status_code == 200
    assert res_star.json()["detected_shape"] == "freeform"


def test_items_analyze_blocks_path_traversal(item_env: Path) -> None:
    client = TestClient(create_app())
    res = client.post(
        "/items/analyze",
        headers={"X-Internal-Token": "item-analyze-token"},
        json={"source_path": "../../.env", "width_mm": 50.0},
    )
    assert res.status_code == 403
