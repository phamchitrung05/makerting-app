"""
Bộ kiểm thử Task I6 — Solver Die-cut 180° (`freeform_solver`) &
Xuất file sản xuất PDF đa Layer (Form XObject + Overlay Phôi Bon) + `.PLT` + `.SVG`.
"""

from __future__ import annotations

import shutil
from pathlib import Path

import cv2
import numpy as np
import pikepdf
import pymupdf
import pytest
from fastapi.testclient import TestClient
from PIL import Image

from app.main import create_app
from app.features.imposition.schemas.layout import BoxMM, ItemSpec, LayoutCalculateRequest, SheetSpec
from app.features.imposition.services.nesting.calculator import calculate_layout

REPO_BON_PDF = Path(__file__).resolve().parents[4] / "storage" / "app" / "imposition" / "templates" / "bon-330x420-malibu.pdf"
PT_TO_MM = 25.4 / 72.0


@pytest.fixture()
def export_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    jail = tmp_path / "imposition"
    (jail / "templates").mkdir(parents=True, exist_ok=True)
    (jail / "uploads").mkdir(parents=True, exist_ok=True)
    (jail / "exports").mkdir(parents=True, exist_ok=True)

    shutil.copyfile(REPO_BON_PDF, jail / "templates" / "bon-330x420-malibu.pdf")

    # Tạo 2 mẫu ảnh tròn sắc nét khác màu để test xuất PDF 2 trang (Mẫu A & Mẫu B tách tờ)
    for name, color in [("mau_a.png", (30, 120, 220)), ("mau_b.png", (215, 70, 50))]:
        img = np.full((600, 600, 3), 255, dtype=np.uint8)
        cv2.circle(img, (300, 300), 260, color, thickness=-1)
        cv2.circle(img, (300, 300), 80, (255, 255, 255), thickness=-1)
        Image.fromarray(img).save(jail / "uploads" / name, format="PNG")

    monkeypatch.delenv("IMPOSITION_ALLOWED_BASE_DIR", raising=False); monkeypatch.setenv("PYTHON_ENGINE_ALLOWED_BASE_DIRS", str(jail))
    monkeypatch.delenv("IMPOSITION_ENGINE_TOKEN", raising=False); monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "export-secret-token")
    return jail


def test_freeform_180_pairwise_nesting_beats_single_bbox_grid() -> None:
    """Tam giác vuông 80×80mm: ghép cặp đối đầu 180° lồng khít phải cho nhiều con/tờ hơn lưới hộp bao đơn thuần."""
    triangle_mm = [[0.0, 0.0], [80.0, 0.0], [0.0, 80.0]]
    req = LayoutCalculateRequest(
        sheet=SheetSpec(
            width_mm=330.0,
            height_mm=420.0,
            safe_box_mm=BoxMM(x=12.0, y=2.5, width=306.0, height=415.0),
        ),
        item=ItemSpec(
            shape="freeform",
            width_mm=80.0,
            height_mm=80.0,
            contour_polygon_mm=triangle_mm,
        ),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
    )
    res = calculate_layout(req)
    by_strategy = {c.strategy: c.items_per_sheet for c in res.candidates}

    assert res.selected_strategy == "freeform_pair_180"
    assert res.items_per_sheet > by_strategy["grid_0"]
    rotations = {p.rotation_deg for p in res.placements}
    assert any(r in (180.0, 270.0) for r in rotations)


def test_end_to_end_export_pdf_multilayer_form_xobject_plt_and_svg(export_env: Path) -> None:
    """
    Chạy trọn vòng đời: Analyze Mẫu A & Mẫu B → Layout 72 con/tờ (Ø42mm) → Export PDF 2 trang
    trên phôi thật `bon-330x420-malibu.pdf` + `.PLT` + `.SVG` rồi kiểm định bằng pikepdf & PyMuPDF.
    """
    client = TestClient(create_app())
    headers = {"X-Internal-Token": "export-secret-token"}

    analyzed_items = []
    for key in ("mau_a", "mau_b"):
        r = client.post(
            "/api/imposition/items/analyze",
            headers=headers,
            json={
                "source_path": f"uploads/{key}.png",
                "output_processed_path": f"uploads/{key}_processed.png",
                "bg_removal_mode": "flood_fill",
                "width_mm": 40.0,
                "height_mm": 40.0,
                "dimension_mode": "artwork_size",
                "offset_mm": 1.0,
            },
        )
        assert r.status_code == 200
        analyzed_items.append(r.json())

    layout_res = client.post(
        "/api/imposition/layout/calculate",
        headers=headers,
        json={
            "sheet": {
                "width_mm": 330.0,
                "height_mm": 420.0,
                "safe_box_mm": {"x": 12.0, "y": 2.5, "width": 306.0, "height": 415.0},
            },
            "item": {"shape": "circle", "width_mm": 40.0, "offset_mm": 1.0, "dimension_mode": "artwork_size"},
            "gap_x_mm": 1.0,
            "gap_y_mm": 1.0,
            "include_placements": True,
        },
    )
    assert layout_res.status_code == 200
    layout = layout_res.json()
    assert layout["items_per_sheet"] == 72

    sheets_payload = []
    for idx, item_info in enumerate(analyzed_items):
        sheets_payload.append(
            {
                "label": f"Mẫu {idx + 1}",
                "copies": 2 if idx == 0 else 3,
                "image_path": item_info["processed_path"],
                "artwork_width_mm": item_info["artwork_width_mm"],
                "artwork_height_mm": item_info["artwork_height_mm"],
                "cut_width_mm": item_info["cut_width_mm"],
                "cut_height_mm": item_info["cut_height_mm"],
                "bleed_pad_mm": item_info["bleed_pad_mm"],
                "bezier_paths": item_info["bezier_paths"],
                "placements": layout["placements"],
            }
        )

    export_res = client.post(
        "/api/imposition/exports/generate",
        headers=headers,
        json={
            "sheet_width_mm": 330.0,
            "sheet_height_mm": 420.0,
            "template_pdf_path": "templates/bon-330x420-malibu.pdf",
            "plt_profile": {
                "units_per_mm": 40.0,
                "header_raw": "PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;",
                "footer_raw": "PU;!PG;",
                "mark_offset_x_mm": 9.0,
                "mark_offset_y_mm": 9.0,
                "axis_swapped": True,
            },
            "cut_layer_config": {
                "stroke_width_pt": 0.283,
                "stroke_cmyk": [0, 0, 0, 1],
                "requires_spot_color": False,
            },
            "sheets": sheets_payload,
            "output_pdf_path": "exports/job_001/production.pdf",
            "output_plt_path": "exports/job_001/cut.plt",
            "output_svg_path": "exports/job_001/cut.svg",
        },
    )

    assert export_res.status_code == 200
    body = export_res.json()
    assert body["ok"] is True
    assert body["page_count"] == 2
    assert body["total_cut_paths"] == 144  # 72 con × 2 trang
    assert body["form_xobject_count"] == 2  # Chỉ nhúng 2 Form XObject cho 144 con tem!

    # 1. Kiểm định PDF bằng PyMuPDF & pikepdf: kích thước chuẩn ±0.01 mm, đủ 6 OCG layers, có Form XObject
    pdf_file = export_env / body["pdf_path"]
    doc = pymupdf.open(str(pdf_file))
    try:
        assert doc.page_count == 2
        for pno in range(2):
            rect = doc[pno].rect
            assert abs(rect.width * PT_TO_MM - 330.0) <= 0.01
            assert abs(rect.height * PT_TO_MM - 420.0) <= 0.01
        ocgs = doc.get_ocgs()
        layer_names = {info["name"] for info in ocgs.values()}
        assert {"Layer 1", "Cut Layer", "Mark Layer", "Assist Layer", "Extra Layer"}.issubset(layer_names)
    finally:
        doc.close()

    with pikepdf.open(str(pdf_file)) as pdf:
        assert "/PieceInfo" not in pdf.Root
        assert "/Metadata" not in pdf.Root
        for pno in range(2):
            page_obj = pdf.pages[pno].obj
            assert "/PieceInfo" not in page_obj
            assert "/Thumb" not in page_obj
            xobjs = pdf.pages[pno]["/Resources"]["/XObject"]
            form_obj = xobjs[f"/FmItem{pno}"]
            assert str(form_obj["/Subtype"]) == "/Form"

    assert b"AIPDFPrivateData" not in pdf_file.read_bytes()

    # 2. Kiểm định file .PLT: đúng header/footer Malibu Print & đủ 72 lệnh PD cắt
    plt_text = (export_env / body["plt_path"]).read_text(encoding="latin1")
    assert plt_text.startswith("PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;")
    assert plt_text.endswith("PU;!PG;")
    assert plt_text.count(";PD") == 72

    # 3. Kiểm định file .SVG: đúng kích thước mm, đủ 4 dấu bon & 72 đường cắt
    svg_text = (export_env / body["svg_path"]).read_text(encoding="utf-8")
    assert 'width="330.000mm"' in svg_text
    assert 'height="420.000mm"' in svg_text
    assert svg_text.count("<circle ") == 4
    assert svg_text.count("<path ") == 72


def test_export_supports_spot_color_cutcontour_and_blocks_path_traversal(export_env: Path) -> None:
    client = TestClient(create_app())
    headers = {"X-Internal-Token": "export-secret-token"}

    base_payload = {
        "sheet_width_mm": 330.0,
        "sheet_height_mm": 480.0,
        "cut_layer_config": {
            "stroke_width_pt": 0.25,
            "requires_spot_color": True,
            "spot_color_name": "CutContour",
        },
        "sheets": [
            {
                "label": "Test Spot",
                "artwork_width_mm": 50.0,
                "artwork_height_mm": 50.0,
                "cut_width_mm": 50.0,
                "cut_height_mm": 50.0,
                "placements": [
                    {
                        "index": 1,
                        "cut_order": 1,
                        "x_mm": 20.0,
                        "y_mm": 20.0,
                        "center_x_mm": 45.0,
                        "center_y_mm": 45.0,
                        "width_mm": 50.0,
                        "height_mm": 50.0,
                        "rotation_deg": 0.0,
                        "row": 0,
                        "col": 0,
                    }
                ],
            }
        ],
        "output_pdf_path": "exports/spot/test_spot.pdf",
    }

    res = client.post("/api/imposition/exports/generate", headers=headers, json=base_payload)
    assert res.status_code == 200
    with pikepdf.open(str(export_env / "exports" / "spot" / "test_spot.pdf")) as pdf:
        cs = pdf.pages[0]["/Resources"]["/ColorSpace"]["/CSCut"]
        assert str(cs[0]) == "/Separation"
        assert str(cs[1]) == "/CutContour"

    bad_payload = {**base_payload, "output_pdf_path": "../../evil.pdf"}
    assert client.post("/api/imposition/exports/generate", headers=headers, json=bad_payload).status_code == 403
