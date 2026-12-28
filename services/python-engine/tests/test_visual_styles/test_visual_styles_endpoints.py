"""Unit & API tests cho Python Visual Styles Analyzer (`/api/visual-styles/*`)."""

from __future__ import annotations

import base64
import io

from fastapi.testclient import TestClient
from PIL import Image, ImageDraw

from app.main import create_app


def _make_client(monkeypatch) -> tuple[TestClient, dict[str, str]]:
    monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "test-visual-token")
    app = create_app()
    return TestClient(app), {"X-Internal-Token": "test-visual-token"}


def _img_to_b64(img: Image.Image, fmt: str = "PNG") -> str:
    buf = io.BytesIO()
    img.save(buf, format=fmt)
    return base64.b64encode(buf.getvalue()).decode("ascii")


def test_analyze_image_crop_and_lab_palette_ratios(monkeypatch):
    client, headers = _make_client(monkeypatch)

    # Nửa trái xanh dương (chứa background ngoài vùng crop), nửa phải chia đều vàng be & cam đậm
    img = Image.new("RGB", (200, 100), (0, 0, 255))
    draw = ImageDraw.Draw(img)
    draw.rectangle([100, 0, 150, 100], fill=(245, 235, 210))
    draw.rectangle([150, 0, 200, 100], fill=(230, 100, 20))

    resp = client.post(
        "/api/visual-styles/analyze-image",
        headers=headers,
        json={
            "image_base64": _img_to_b64(img),
            "crop_rect": {"x": 0.5, "y": 0.0, "width": 0.5, "height": 1.0},
            "palette_size": 4,
        },
    )
    assert resp.status_code == 200
    data = resp.json()
    assert data["width"] == 200
    assert data["height"] == 100
    assert data["cropped_width"] == 100
    assert data["cropped_height"] == 100
    assert data["aspect_ratio"] == 1.0
    assert data["has_transparency"] is False
    assert len(data["sha256"]) == 64
    assert len(data["phash"]) == 16
    assert len(data["dhash"]) == 16

    palette = data["palette"]
    assert len(palette) >= 2
    total_ratio = sum(s["ratio"] for s in palette)
    assert 0.98 <= total_ratio <= 1.02
    # Vùng xanh dương (ngoài crop) không được lọt vào bảng màu
    for swatch in palette:
        r, g, b = swatch["rgb"]
        assert not (b > 200 and r < 50)


def test_analyze_transparent_png_excludes_alpha_background(monkeypatch):
    client, headers = _make_client(monkeypatch)

    # Nền trong suốt hoàn toàn, giữa có ô đỏ 40×40
    img = Image.new("RGBA", (100, 100), (0, 0, 0, 0))
    draw = ImageDraw.Draw(img)
    draw.rectangle([30, 30, 70, 70], fill=(200, 30, 30, 255))

    resp = client.post(
        "/api/visual-styles/analyze-image",
        headers=headers,
        json={"image_base64": _img_to_b64(img), "palette_size": 4},
    )
    assert resp.status_code == 200
    data = resp.json()
    assert data["has_transparency"] is True
    assert 0.1 < data["opaque_ratio"] < 0.25
    assert len(data["palette"]) == 1
    r, g, b = data["palette"][0]["rgb"]
    assert r > 180 and g < 50 and b < 50


def test_check_duplicates_detects_exact_and_near_hashes(monkeypatch):
    client, headers = _make_client(monkeypatch)

    img1 = Image.new("RGB", (128, 128), (240, 220, 190))
    d1 = ImageDraw.Draw(img1)
    d1.ellipse([20, 20, 108, 108], fill=(180, 60, 40))
    d1.rectangle([45, 50, 83, 78], fill=(255, 255, 255))

    # Bản thay đổi nhẹ 1 góc (near duplicate)
    img2 = img1.copy()
    d2 = ImageDraw.Draw(img2)
    d2.rectangle([0, 0, 6, 6], fill=(235, 215, 185))

    # Ảnh hoàn toàn khác
    img3 = Image.new("RGB", (128, 128), (10, 20, 30))
    d3 = ImageDraw.Draw(img3)
    d3.line([0, 128, 128, 0], fill=(0, 255, 255), width=12)

    a1 = client.post("/api/visual-styles/analyze-image", headers=headers, json={"image_base64": _img_to_b64(img1)}).json()
    a2 = client.post("/api/visual-styles/analyze-image", headers=headers, json={"image_base64": _img_to_b64(img2)}).json()
    a3 = client.post("/api/visual-styles/analyze-image", headers=headers, json={"image_base64": _img_to_b64(img3)}).json()

    dup_resp = client.post(
        "/api/visual-styles/check-duplicates",
        headers=headers,
        json={
            "sha256": a1["sha256"],
            "phash": a1["phash"],
            "dhash": a1["dhash"],
            "max_hamming_distance": 10,
            "candidates": [
                {"id": "exact", "sha256": a1["sha256"], "phash": a1["phash"], "dhash": a1["dhash"]},
                {"id": "near", "sha256": a2["sha256"], "phash": a2["phash"], "dhash": a2["dhash"]},
                {"id": "different", "sha256": a3["sha256"], "phash": a3["phash"], "dhash": a3["dhash"]},
            ],
        },
    )
    assert dup_resp.status_code == 200
    result = dup_resp.json()
    assert [m["id"] for m in result["exact_duplicates"]] == ["exact"]
    assert [m["id"] for m in result["near_duplicates"]] == ["near"]


def test_visual_styles_endpoints_enforce_token_and_path_jail(monkeypatch):
    client, headers = _make_client(monkeypatch)

    # Thiếu token -> 401
    assert client.post("/api/visual-styles/analyze-image", json={"image_base64": "abc"}).status_code == 401

    # Cố gắng path traversal -> 403
    resp = client.post(
        "/api/visual-styles/analyze-image",
        headers=headers,
        json={"file_path": "../../.env"},
    )
    assert resp.status_code == 403
