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
import zstandard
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


def test_negative_offset_packs_by_outer_artwork_without_overlapping_neighbors() -> None:
    """
    Hồi quy lỗi thực tế: tem 202 × 119.45 mm ở chế độ `freeform` với `offset_mm = -0.5`, `gap = 0`:
    - Kể cả khi `contour_polygon_mm` cũ có kích thước đường bế đã thu nhỏ (201 × 118.45 mm),
      solver PHẢI giữ khoảng xếp tối thiểu bằng đúng kích thước hình in `202 × 119.45 mm`
      để các hình in sát cạnh nhau (không chồng đè) còn đường bế nằm lùi 0.5 mm vào trong.
    - Đồng thời `artwork_size` với `offset_mm < 0` phải giữ `effective_item_mm == artwork_mm`.
    """
    shrunk_cut_poly = [[0.0, 0.0], [201.0, 0.0], [201.0, 118.45], [0.0, 118.45]]
    req = LayoutCalculateRequest(
        sheet=SheetSpec(
            width_mm=330.0,
            height_mm=420.0,
            safe_box_mm=BoxMM(x=2.5, y=2.5, width=325.0, height=415.0),
        ),
        item=ItemSpec(
            shape="freeform",
            width_mm=202.0,
            height_mm=119.45,
            offset_mm=-0.5,
            dimension_mode="artwork_size",
            contour_polygon_mm=shrunk_cut_poly,
        ),
        gap_x_mm=0.0,
        gap_y_mm=0.0,
    )
    res = calculate_layout(req)

    assert res.effective_item_mm.width_mm == 202.0
    assert res.effective_item_mm.height_mm == 119.45
    assert res.items_per_sheet >= 4
    for p in res.placements:
        if p.rotation_deg in (90.0, 270.0):
            assert abs(p.width_mm - 119.45) <= 0.01
            assert abs(p.height_mm - 202.0) <= 0.01
        else:
            assert abs(p.width_mm - 202.0) <= 0.01
            assert abs(p.height_mm - 119.45) <= 0.01

    # Kiểm tra từng cặp con tem không bao giờ chồng đè hình in `202.0 × 119.45`
    for i, a in enumerate(res.placements):
        for b in res.placements[i + 1 :]:
            sep_x = max(b.x_mm - (a.x_mm + a.width_mm), a.x_mm - (b.x_mm + b.width_mm))
            sep_y = max(b.y_mm - (a.y_mm + a.height_mm), a.y_mm - (b.y_mm + b.height_mm))
            assert sep_x >= -0.02 or sep_y >= -0.02

    # Kiểm chứng riêng trường hợp `grid_90` (4 con/tờ như trên Studio): khoảng cách tâm đúng 119.45 × 202.0 mm
    res_g90 = calculate_layout(req.model_copy(update={"layout_mode": "grid_90"}))
    assert res_g90.items_per_sheet == 4
    for p in res_g90.placements:
        assert abs(p.width_mm - 119.45) <= 0.01
        assert abs(p.height_mm - 202.0) <= 0.01
    for i, a in enumerate(res_g90.placements):
        for b in res_g90.placements[i + 1 :]:
            sep_x = max(b.x_mm - (a.x_mm + a.width_mm), a.x_mm - (b.x_mm + b.width_mm))
            sep_y = max(b.y_mm - (a.y_mm + a.height_mm), a.y_mm - (b.y_mm + b.height_mm))
            assert sep_x >= -0.02 or sep_y >= -0.02


def test_freeform_staggered_nesting_matches_53_circles_51mm_with_keepouts() -> None:
    """
    Hồi quy đúng ca thực tế trên Studio: tem tròn Ø51mm (`offset = -0.5`, `gap = 0`) trên khổ 330×420
    (Assist Layer 325×415mm + 4 góc bon khuyết):
    - Ở chế độ `Tròn` (`circle`): `honeycomb_v` đạt 53 con/tờ.
    - Ở chế độ `Bế theo viền` (`freeform`) với đa giác tròn 36 cạnh: PHẢI xếp so le (`honeycomb_v`)
      đạt đúng 53 con/tờ như hình tròn, không bị rơi về 48 con `grid_0`, không chồng đè và không chạm 4 dấu bon!
    """
    import math

    assist_outer = BoxMM(x=2.5, y=2.5, width=325.0, height=415.0)
    keepouts = [
        BoxMM(x=2.5, y=6.0, width=9.5, height=6.0),
        BoxMM(x=318.0, y=6.0, width=9.5, height=6.0),
        BoxMM(x=2.5, y=408.0, width=9.5, height=6.0),
        BoxMM(x=318.0, y=408.0, width=9.5, height=6.0),
    ]
    sheet = SheetSpec(
        width_mm=330.0,
        height_mm=420.0,
        safe_box_mm=assist_outer,
        keepout_rects_mm=keepouts,
    )

    res_circle = calculate_layout(
        LayoutCalculateRequest(
            sheet=sheet,
            item=ItemSpec(shape="circle", width_mm=51.0, offset_mm=-0.5, dimension_mode="artwork_size"),
            gap_x_mm=0.0,
            gap_y_mm=0.0,
        )
    )
    assert res_circle.items_per_sheet == 53

    # Đa giác tròn 36 cạnh Ø51mm mô phỏng đường viền trích từ ảnh thật
    r = 25.5
    circle_poly = [
        [round(r + r * math.cos(2.0 * math.pi * k / 36), 3), round(r + r * math.sin(2.0 * math.pi * k / 36), 3)]
        for k in range(36)
    ]
    res_free = calculate_layout(
        LayoutCalculateRequest(
            sheet=sheet,
            item=ItemSpec(
                shape="freeform",
                width_mm=51.0,
                height_mm=51.0,
                offset_mm=-0.5,
                dimension_mode="artwork_size",
                contour_polygon_mm=circle_poly,
            ),
            gap_x_mm=0.0,
            gap_y_mm=0.0,
        )
    )

    assert res_free.items_per_sheet == 53
    assert res_free.selected_strategy == "honeycomb_v"
    assert abs(res_free.utilization_percent - res_circle.utilization_percent) <= 1.5
    assert res_free.elapsed_ms < 150.0

    # Kiểm tra từng cặp hình tròn không chồng đè và 0 con chạm 4 ô khuyết bon
    for i, a in enumerate(res_free.placements):
        for b in res_free.placements[i + 1 :]:
            dist = math.hypot(a.center_x_mm - b.center_x_mm, a.center_y_mm - b.center_y_mm)
            assert dist >= 51.0 - 0.15, f"Overlap #{i}-#{b.index}: dist={dist:.3f}"
        for k in keepouts:
            nx = min(max(a.center_x_mm, k.x), k.x + k.width)
            ny = min(max(a.center_y_mm, k.y), k.y + k.height)
            assert math.hypot(a.center_x_mm - nx, a.center_y_mm - ny) >= r - 0.15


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
    assert body["total_cut_paths"] == 72  # 1 Artboard dùng chung Cut Layer 72 con cho cả 2 Print Layer
    assert body["form_xobject_count"] == 2  # Chỉ nhúng 2 Form XObject cho 2 mẫu (144 con tem)!

    # 1. Kiểm định PDF bằng PyMuPDF & pikepdf:
    # Giữ đúng 1 trang PDF khớp 1 Artboard của phôi AI24 để Illustrator mở nguyên vẹn đủ 7 layer (2 Print Layer + 5 Layer bon/cắt)!
    pdf_file = export_env / body["pdf_path"]
    doc = pymupdf.open(str(pdf_file))
    try:
        assert doc.page_count == 1
        rect = doc[0].rect
        assert abs(rect.width * PT_TO_MM - 330.0) <= 0.01
        assert abs(rect.height * PT_TO_MM - 420.0) <= 0.01
        ocgs = doc.get_ocgs()
        layer_names = {info["name"] for info in ocgs.values()}
        assert {
            "Layer 1 - Mau 1",
            "Layer 2 - Mau 2",
            "Cut Layer",
            "Mark Layer",
            "Assist Layer",
            "Extra Layer",
        }.issubset(layer_names)
    finally:
        doc.close()

    with pikepdf.open(str(pdf_file)) as pdf:
        assert len(pdf.pages) == 1
        assert "/PieceInfo" not in pdf.Root
        assert "/Metadata" not in pdf.Root
        page_obj = pdf.pages[0].obj
        assert "/PieceInfo" in page_obj
        assert "/Thumb" not in page_obj
        xobjs = pdf.pages[0]["/Resources"]["/XObject"]
        for idx in range(2):
            form_obj = xobjs[f"/FmItem{idx}"]
            assert str(form_obj["/Subtype"]) == "/Form"
            img_obj = form_obj["/Resources"]["/XObject"]["/Img0"]
            assert str(img_obj["/ColorSpace"][0]) == "/ICCBased"

        import io
        priv = page_obj["/PieceInfo"]["/Illustrator"]["/Private"]
        num_blocks = int(priv["/NumBlock"])
        blob = b"".join(bytes(priv[f"/AIPDFPrivateData{i}"].read_bytes()) for i in range(1, num_blocks + 1))
        with zstandard.ZstdDecompressor().stream_reader(io.BytesIO(blob[len(b"%AI24_ZStandard_Data"):])) as reader:
            raw_ai = reader.read()
        for expected_layer in (
            b"(Layer 1 - Mau 1) Ln",
            b"(Layer 2 - Mau 2) Ln",
            b"(Crease Layer) Ln",
            b"(Cut Layer) Ln",
            b"(Mark Layer) Ln",
            b"(Assist Layer) Ln",
            b"(Extra Layer) Ln",
        ):
            assert expected_layer in raw_ai, f"Missing multi-sheet Illustrator layer {expected_layer!r}"

        # Mẫu 1 bật mắt (visible=1), Mẫu 2 tắt mắt (visible=0), mỗi layer chứa đủ 72 raster CMYK
        l1_s = raw_ai.index(b"(Layer 1 - Mau 1) Ln")
        l1_e = raw_ai.index(b"%AI5_EndLayer--", l1_s)
        l2_s = raw_ai.index(b"(Layer 2 - Mau 2) Ln")
        l2_e = raw_ai.index(b"%AI5_EndLayer--", l2_s)
        assert b"1 1 1 1 0 0 1 0 79 128 255 0 50 0 Lb" in raw_ai[l1_s - 60 : l1_s]
        assert b"1 1 1 0 0 0 1 6 255 128 0 0 50 0 Lb" in raw_ai[l2_s - 60 : l2_s]
        assert raw_ai[l1_s:l1_e].count(b"%AI5_BeginRaster") == 72
        assert raw_ai[l2_s:l2_e].count(b"%AI5_BeginRaster") == 72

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


def test_single_page_export_preserves_all_illustrator_layers_and_icc_cmyk_colors(export_env: Path) -> None:
    """Xác minh file PDF 1 trang dùng phôi bon Illustrator giữ đủ 6 layer gốc (Layer 1 có ảnh CMYK chuẩn ICC, Cut Layer có đường bế, Mark Layer giữ nguyên 4 bon)."""
    client = TestClient(create_app())
    headers = {"X-Internal-Token": "export-secret-token"}

    # Tạo tem màu đỏ tươi sRGB (238, 41, 37) có nền trong suốt ở 4 góc
    img_path = export_env / "uploads" / "red-oval.png"
    rgba = np.zeros((320, 480, 4), dtype=np.uint8)
    cv2.ellipse(rgba, (240, 160), (220, 140), 0, 0, 360, (238, 41, 37, 255), -1)
    Image.fromarray(rgba).save(img_path)

    analyze_res = client.post(
        "/api/imposition/items/analyze",
        headers=headers,
        json={
            "source_path": "uploads/red-oval.png",
            "output_processed_path": "uploads/red-oval_processed.png",
            "width_mm": 120.0,
            "height_mm": 80.0,
            "dimension_mode": "artwork_size",
            "bg_removal_mode": "flood_fill",
        },
    )
    assert analyze_res.status_code == 200
    analyzed = analyze_res.json()

    placements = [
        {
            "index": 1,
            "cut_order": 1,
            "x_mm": 35.0,
            "y_mm": 35.0,
            "center_x_mm": 95.0,
            "center_y_mm": 75.0,
            "width_mm": 120.0,
            "height_mm": 80.0,
            "rotation_deg": 0.0,
            "row": 0,
            "col": 0,
        },
        {
            "index": 2,
            "cut_order": 2,
            "x_mm": 170.0,
            "y_mm": 35.0,
            "center_x_mm": 210.0,
            "center_y_mm": 95.0,
            "width_mm": 80.0,
            "height_mm": 120.0,
            "rotation_deg": 90.0,
            "row": 0,
            "col": 1,
        },
    ]

    export_res = client.post(
        "/api/imposition/exports/generate",
        headers=headers,
        json={
            "sheet_width_mm": 330.0,
            "sheet_height_mm": 420.0,
            "template_pdf_path": "templates/bon-330x420-malibu.pdf",
            "cut_layer_config": {
                "stroke_width_pt": 0.283,
                "stroke_cmyk": [0, 0, 0, 1],
                "requires_spot_color": False,
            },
            "sheets": [
                {
                    "label": "Red Oval",
                    "image_path": analyzed["processed_path"],
                    "artwork_width_mm": 120.0,
                    "artwork_height_mm": 80.0,
                    "cut_width_mm": 120.0,
                    "cut_height_mm": 80.0,
                    "bleed_pad_mm": 0.0,
                    "bezier_paths": analyzed["bezier_paths"],
                    "placements": placements,
                }
            ],
            "output_pdf_path": "exports/ai_layers/single.pdf",
        },
    )
    assert export_res.status_code == 200
    pdf_file = export_env / "exports" / "ai_layers" / "single.pdf"

    with pikepdf.open(str(pdf_file)) as pdf:
        page_obj = pdf.pages[0].obj
        assert "/PieceInfo" in page_obj
        assert "/Thumb" not in page_obj
        assert "/Metadata" not in pdf.Root

        # Kiểm tra PDF content stream gắn /ICCBased sRGB
        img_obj = pdf.pages[0]["/Resources"]["/XObject"]["/FmItem0"]["/Resources"]["/XObject"]["/Img0"]
        assert str(img_obj["/ColorSpace"][0]) == "/ICCBased"

        # Giải nén luồng AI24 native Illustrator và kiểm tra đủ 6 layer + nội dung đúng tầng
        private = page_obj["/PieceInfo"]["/Illustrator"]["/Private"]
        num_blocks = int(private["/NumBlock"])
        assert num_blocks >= 1
        blob = b"".join(bytes(private[f"/AIPDFPrivateData{i}"].read_bytes()) for i in range(1, num_blocks + 1))
        assert blob.startswith(b"%AI24_ZStandard_Data")
        raw_ai = zstandard.ZstdDecompressor().decompress(blob[len(b"%AI24_ZStandard_Data"):], max_output_size=64 * 1024 * 1024)

        for layer_name in (b"(Layer 1) Ln", b"(Crease Layer) Ln", b"(Cut Layer) Ln", b"(Mark Layer) Ln", b"(Assist Layer) Ln", b"(Extra Layer) Ln"):
            assert layer_name in raw_ai, f"Missing native Illustrator layer {layer_name!r}"

        # Kiểm tra Layer 1 chứa đúng 2 khối ảnh CMYK (%AI5_BeginRaster) và Cut Layer chứa đường bế
        l1_start = raw_ai.index(b"(Layer 1) Ln")
        l1_end = raw_ai.index(b"%AI5_EndLayer--", l1_start)
        l1_block = raw_ai[l1_start:l1_end]
        assert l1_block.count(b"%AI5_BeginRaster") == 2
        assert l1_block.count(b"/DeviceCMYK XN") == 2
        assert l1_block.count(b"%%EndData") == 2

        cut_start = raw_ai.index(b"(Cut Layer) Ln")
        cut_end = raw_ai.index(b"%AI5_EndLayer--", cut_start)
        cut_block = raw_ai[cut_start:cut_end]
        assert b"0.283 w" in cut_block
        assert cut_block.count(b"\r\ns\r\n") >= 2

        mark_start = raw_ai.index(b"(Mark Layer) Ln")
        mark_end = raw_ai.index(b"%AI5_EndLayer--", mark_start)
        assert raw_ai[mark_start:mark_end].count(b"\r\nf\r\n") == 4


def test_ai_raster_matrix_keeps_artwork_upright_and_centered_for_all_rotations() -> None:
    """
    Hồi quy lỗi lật ngược & lệch khung trên Illustrator:
    Toán tử `XI` của Illustrator dùng cục bộ `u ∈ [0..px_w], v ∈ [0..-px_h]` (hàng đầu = 0, hàng cuối = -px_h).
    Kiểm chứng ma trận biến đổi có định thức dương (`det > 0`, không phản chiếu lật ngược)
    và 4 góc ảnh rơi chính xác 100% vào khung placement ở mọi góc xoay `0°, 90°, 180°, 270°`.
    """
    from app.features.imposition.services.export.ai_private_builder import MM_TO_PT, _build_ai_raster_matrix

    px_w, px_h = 1200, 400
    draw_w, draw_h = 120.0, 40.0

    def _apply(m: tuple[float, float, float, float, float, float], u: float, v: float) -> tuple[float, float]:
        a, b, c, d, tx, ty = m
        return a * u + c * v + tx, b * u + d * v + ty

    for rot, box_w, box_h, expected_tl, expected_br in (
        (0.0, 120.0, 40.0, (20.0, -30.0), (140.0, -70.0)),
        (90.0, 40.0, 120.0, (60.0, -30.0), (20.0, -150.0)),
        (180.0, 120.0, 40.0, (140.0, -70.0), (20.0, -30.0)),
        (270.0, 40.0, 120.0, (20.0, -150.0), (60.0, -30.0)),
    ):
        mat = _build_ai_raster_matrix(
            px_w=px_w,
            px_h=px_h,
            draw_width_mm=draw_w,
            draw_height_mm=draw_h,
            x_mm=20.0,
            y_mm=30.0,
            width_mm=box_w,
            height_mm=box_h,
            rotation_deg=rot,
        )
        a, b, c, d, _tx, _ty = mat
        assert (a * d - b * c) > 0.0, f"Matrix flipped/mirrored at rot={rot}: det={a*d - b*c}"

        tl = _apply(mat, 0.0, 0.0)
        br = _apply(mat, float(px_w), -float(px_h))
        center = _apply(mat, px_w * 0.5, -px_h * 0.5)

        assert abs(tl[0] - expected_tl[0] * MM_TO_PT) <= 0.05
        assert abs(tl[1] - expected_tl[1] * MM_TO_PT) <= 0.05
        assert abs(br[0] - expected_br[0] * MM_TO_PT) <= 0.05
        assert abs(br[1] - expected_br[1] * MM_TO_PT) <= 0.05
        assert abs(center[0] - (20.0 + box_w * 0.5) * MM_TO_PT) <= 0.05
        assert abs(center[1] - (-(30.0 + box_h * 0.5)) * MM_TO_PT) <= 0.05


def test_separate_pdf_per_item_generates_independent_6layer_ai24_pdfs(export_env: Path) -> None:
    """
    Khi truyền `output_pdf_path` riêng cho từng mẫu (Mẫu A & Mẫu B cùng kích thước):
    - Xuất ra 2 file PDF HOÀN TOÀN ĐỘC LẬP (không gộp chung, không 2 artboard).
    - Mỗi file PDF chỉ có đúng 1 trang = 1 Artboard và giữ nguyên đủ 6 layer native Illustrator (`Layer 1`, `Crease`, `Cut`, `Mark`, `Assist`, `Extra`).
    - Xuất 1 file `.PLT` & `.SVG` dùng chung cho cả 2 mẫu.
    """
    import io

    client = TestClient(create_app())
    headers = {"X-Internal-Token": "export-secret-token"}

    pl = {
        "index": 1,
        "cut_order": 1,
        "x_mm": 30.0,
        "y_mm": 30.0,
        "center_x_mm": 55.5,
        "center_y_mm": 55.5,
        "width_mm": 51.0,
        "height_mm": 51.0,
        "rotation_deg": 0.0,
        "row": 0,
        "col": 0,
    }
    res = client.post(
        "/api/imposition/exports/generate",
        headers=headers,
        json={
            "sheet_width_mm": 330.0,
            "sheet_height_mm": 420.0,
            "template_pdf_path": "templates/bon-330x420-malibu.pdf",
            "cut_layer_config": {"stroke_width_pt": 0.283, "stroke_cmyk": [0, 0, 0, 1]},
            "sheets": [
                {
                    "item_id": 101,
                    "label": "Xanh Dương",
                    "copies": 2,
                    "output_pdf_path": "exports/sep/IMP-item101-xanh-duong.pdf",
                    "image_path": "uploads/mau_a.png",
                    "artwork_width_mm": 51.0,
                    "artwork_height_mm": 51.0,
                    "cut_width_mm": 50.0,
                    "cut_height_mm": 50.0,
                    "placements": [pl],
                },
                {
                    "item_id": 102,
                    "label": "Xanh Lá",
                    "copies": 3,
                    "output_pdf_path": "exports/sep/IMP-item102-xanh-la.pdf",
                    "image_path": "uploads/mau_b.png",
                    "artwork_width_mm": 51.0,
                    "artwork_height_mm": 51.0,
                    "cut_width_mm": 50.0,
                    "cut_height_mm": 50.0,
                    "placements": [pl],
                },
            ],
            "output_pdf_path": "exports/sep/IMP.pdf",
            "output_plt_path": "exports/sep/IMP.plt",
            "output_svg_path": "exports/sep/IMP.svg",
        },
    )
    assert res.status_code == 200
    body = res.json()
    assert len(body["sheet_pdfs"]) == 2
    assert body["sheet_pdfs"][0]["item_id"] == 101
    assert body["sheet_pdfs"][1]["item_id"] == 102
    assert body["sheet_pdfs"][0]["pdf_path"] == "exports/sep/IMP-item101-xanh-duong.pdf"
    assert body["sheet_pdfs"][1]["pdf_path"] == "exports/sep/IMP-item102-xanh-la.pdf"

    for entry in body["sheet_pdfs"]:
        fpath = export_env / entry["pdf_path"]
        assert fpath.is_file()
        with pikepdf.open(str(fpath)) as pdf:
            assert len(pdf.pages) == 1
            priv = pdf.pages[0].obj["/PieceInfo"]["/Illustrator"]["/Private"]
            nb = int(priv["/NumBlock"])
            blob = b"".join(bytes(priv[f"/AIPDFPrivateData{i}"].read_bytes()) for i in range(1, nb + 1))
            with zstandard.ZstdDecompressor().stream_reader(io.BytesIO(blob[len(b"%AI24_ZStandard_Data"):])) as reader:
                raw_ai = reader.read()
            for layer_name in (b"(Layer 1) Ln", b"(Crease Layer) Ln", b"(Cut Layer) Ln", b"(Mark Layer) Ln", b"(Assist Layer) Ln", b"(Extra Layer) Ln"):
                assert layer_name in raw_ai
            l1_s = raw_ai.index(b"(Layer 1) Ln")
            l1_e = raw_ai.index(b"%AI5_EndLayer--", l1_s)
            assert raw_ai[l1_s:l1_e].count(b"%AI5_BeginRaster") == 1


def test_lazy_bleed_and_max_working_dpi_and_layout_lru_cache(export_env: Path) -> None:
    """
    Kiểm định bộ tối ưu tốc độ:
    1. `generate_bleed=False` bỏ qua việc ghi ảnh bleed khi chỉnh thông số Studio, và `max_working_dpi`
       thu mượt ảnh quá lớn nhưng vẫn báo đúng `original_width_px` / `original_height_px`.
    2. `/api/imposition/exports/generate` tự sinh ảnh Outward Bleed on-demand khi `bleed_mm > 0`
       và tái sử dụng cache file bleed ở lần xuất tiếp theo.
    3. `calculate_layout` dùng `@lru_cache` trả về bố cục độc lập, chính xác khi đổi `layout_mode` / `quantity`.
    """
    client = TestClient(create_app())
    headers = {"X-Internal-Token": "export-secret-token"}

    huge_src = export_env / "uploads" / "huge_3200.png"
    canvas = np.full((3200, 3200, 3), 255, dtype=np.uint8)
    cv2.circle(canvas, (1600, 1600), 1400, (210, 50, 45), thickness=-1)
    Image.fromarray(canvas).save(huge_src)

    res_analyze = client.post(
        "/api/imposition/items/analyze",
        headers=headers,
        json={
            "source_path": "uploads/huge_3200.png",
            "output_processed_path": "uploads/huge_proc.png",
            "output_mask_path": "uploads/huge_mask.png",
            "output_bleed_path": "uploads/huge_bleed_skipped.png",
            "generate_bleed": False,
            "max_working_dpi": 400.0,
            "width_mm": 50.0,
            "height_mm": 50.0,
            "dimension_mode": "artwork_size",
            "bleed_mm": 1.5,
            "bg_removal_mode": "flood_fill",
        },
    )
    assert res_analyze.status_code == 200
    ab = res_analyze.json()
    assert ab["original_width_px"] == 3200
    assert ab["original_height_px"] == 3200
    assert ab["trim_width_px"] <= 2400
    assert ab["print_bleed_path"] is None
    assert not (export_env / "uploads" / "huge_bleed_skipped.png").exists()

    # Xuất PDF lần 1 với bleed_mm=1.5 -> exporter tự sinh file bleed cache trên đĩa
    pl = {
        "index": 1,
        "cut_order": 1,
        "x_mm": 25.0,
        "y_mm": 25.0,
        "center_x_mm": 50.0,
        "center_y_mm": 50.0,
        "width_mm": 50.0,
        "height_mm": 50.0,
        "rotation_deg": 0.0,
        "row": 0,
        "col": 0,
    }
    exp_payload = {
        "sheet_width_mm": 330.0,
        "sheet_height_mm": 420.0,
        "sheets": [
            {
                "item_id": 201,
                "label": "Lazy Bleed",
                "copies": 1,
                "image_path": ab["processed_path"],
                "artwork_width_mm": 50.0,
                "artwork_height_mm": 50.0,
                "cut_width_mm": 50.0,
                "cut_height_mm": 50.0,
                "bleed_mm": 1.5,
                "bleed_pad_mm": 0.0,
                "bezier_paths": ab["bezier_paths"],
                "placements": [pl],
            }
        ],
        "output_pdf_path": "exports/lazy/out1.pdf",
    }
    exp1 = client.post("/api/imposition/exports/generate", headers=headers, json=exp_payload)
    assert exp1.status_code == 200
    lazy_bleed_file = export_env / "uploads" / "huge_proc_bleed_1p50mm.png"
    assert lazy_bleed_file.is_file()
    mtime_1 = lazy_bleed_file.stat().st_mtime_ns

    # Xuất PDF lần 2 -> tái sử dụng nguyên file bleed cache (mtime không đổi)
    exp2 = client.post(
        "/api/imposition/exports/generate",
        headers=headers,
        json={**exp_payload, "output_pdf_path": "exports/lazy/out2.pdf"},
    )
    assert exp2.status_code == 200
    assert lazy_bleed_file.stat().st_mtime_ns == mtime_1

    # Cache bình bài: gọi liên tiếp cùng hình học nhưng khác layout_mode & quantity vẫn chính xác
    calc_auto = client.post(
        "/api/imposition/layout/calculate",
        headers=headers,
        json={
            "sheet": {"width_mm": 330, "height_mm": 420},
            "item": {"shape": "circle", "width_mm": 50, "height_mm": 50},
            "gap_x_mm": 2.0,
            "gap_y_mm": 2.0,
            "layout_mode": "auto",
            "quantity": 100,
        },
    ).json()
    calc_grid = client.post(
        "/api/imposition/layout/calculate",
        headers=headers,
        json={
            "sheet": {"width_mm": 330, "height_mm": 420},
            "item": {"shape": "circle", "width_mm": 50, "height_mm": 50},
            "gap_x_mm": 2.0,
            "gap_y_mm": 2.0,
            "layout_mode": "circle_grid",
            "quantity": 500,
        },
    ).json()
    assert calc_auto["items_per_sheet"] >= calc_grid["items_per_sheet"]
    assert calc_grid["selected_strategy"] == "circle_grid"
    assert calc_grid["plan"]["total_requested_items"] == 500


def _build_lollipop_polygon_mm(width_mm: float = 35.0, height_mm: float = 102.3, stem_w_mm: float = 18.0) -> list[list[float]]:
    """Tạo đa giác tem niêm phong đầu tròn (Øwidth_mm) + thân thẳng hẹp (stem_w_mm), mô phỏng mẫu CHÚT HEALTHY."""
    import math

    r = width_mm * 0.5
    cx, cy = r, r
    half_stem = stem_w_mm * 0.5
    dy_join = math.sqrt(max(0.0, r * r - half_stem * half_stem))
    ang_right = math.atan2(dy_join, half_stem)
    ang_left = math.pi - ang_right

    pts: list[list[float]] = []
    # Cung tròn phía trên đi từ mép phải thân vòng qua đỉnh sang mép trái thân (ngược chiều kim đồng hồ trong hệ y xuống)
    steps = 24
    start_a = ang_right
    end_a = ang_left - 2.0 * math.pi  # đi qua -pi/2 (đỉnh y = 0)
    for i in range(steps + 1):
        a = start_a + (end_a - start_a) * (i / steps)
        pts.append([round(cx + r * math.cos(a), 3), round(cy + r * math.sin(a), 3)])
    # Hai góc đáy của thân hẹp
    pts.append([round(cx - half_stem, 3), round(height_mm, 3)])
    pts.append([round(cx + half_stem, 3), round(height_mm, 3)])
    return pts


def _assert_zero_polygon_overlap(poly_mm: list[list[float]], placements: list, min_gap_mm: float = 0.0) -> None:
    """Kiểm tra chéo TẤT CẢ cặp đa giác đã xếp trên tờ bằng `pyclipper`: diện tích giao nhau phải = 0."""
    import pyclipper
    from app.features.imposition.services.nesting.freeform_solver import (
        CLIPPER_SCALE,
        _inflate_polygon,
        _rotate_polygon,
        normalize_freeform_polygon,
    )

    norm = normalize_freeform_polygon(poly_mm)
    assert norm is not None
    base_pts, _, _ = norm

    # Nhỏ hơn min_gap_mm một chút (0.04mm) để dung sai làm tròn số học
    pad = max(0.0, (min_gap_mm - 0.04) * 0.5)
    placed_paths: list[list[list[int]]] = []
    for p in placements:
        rot_pts = _rotate_polygon(base_pts, float(p.rotation_deg))
        inf = _inflate_polygon(rot_pts, pad)
        ox = int(round(float(p.x_mm) * CLIPPER_SCALE))
        oy = int(round(float(p.y_mm) * CLIPPER_SCALE))
        placed_paths.append([[pt[0] + ox, pt[1] + oy] for pt in inf])

    for i in range(len(placed_paths)):
        for j in range(i + 1, len(placed_paths)):
            pc = pyclipper.Pyclipper()
            pc.AddPath(placed_paths[i], pyclipper.PT_SUBJECT, True)
            pc.AddPath(placed_paths[j], pyclipper.PT_CLIP, True)
            inter = pc.Execute(pyclipper.CT_INTERSECTION, pyclipper.PFT_NONZERO, pyclipper.PFT_NONZERO)
            area_mm2 = sum(abs(pyclipper.Area(path)) for path in inter) / (CLIPPER_SCALE * CLIPPER_SCALE)
            assert area_mm2 <= 0.05, f"Overlap between #{i} and #{j}: area={area_mm2:.4f} mm²"


def test_freeform_pair_180_continuous_interlock_removes_inter_pair_gap_and_gains_items() -> None:
    """
    Hồi quy mẫu thực tế CHÚT HEALTHY (35 × 102.3 mm, đầu tròn + thân hẹp 18 mm, gap = 0) trên khổ 330×420:
    - Bản cũ đóng hộp từng cặp (`pair_w ≈ 61.5 mm`) chỉ đạt 40 con/tờ và hở rãnh trắng ~8.5 mm giữa mỗi cặp.
    - Bản mới lồng liên tục (`step_x ≈ 53 mm`) + nhét thêm con lẻ ở mép phải đạt >= 44 con/tờ,
      khoảng cách giữa các con trên cùng 1 hàng đều tăm tắp (không còn rãnh hở giữa các cặp) và 0% chồng đè.
    """
    lollipop = _build_lollipop_polygon_mm(width_mm=35.0, height_mm=102.3, stem_w_mm=18.0)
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
        item=ItemSpec(
            shape="freeform",
            width_mm=35.0,
            height_mm=102.3,
            offset_mm=-0.5,
            dimension_mode="artwork_size",
            contour_polygon_mm=lollipop,
        ),
        gap_x_mm=0.0,
        gap_y_mm=0.0,
    )
    res = calculate_layout(req)

    assert res.selected_strategy == "freeform_pair_180"
    assert res.items_per_sheet >= 44
    _assert_zero_polygon_overlap(lollipop, res.placements, min_gap_mm=0.0)

    # Kiểm tra dọc theo trục lồng cặp: khoảng cách giữa mọi con liền kề đều nhau (~26.5 mm),
    # không còn rãnh hở nhảy vọt giữa cặp 1 và cặp 2 (dù solver chọn hướng 0°/180° hay 90°/270°).
    rots = {p.rotation_deg for p in res.placements}
    if rots <= {0.0, 180.0}:
        row0_xs = sorted(p.x_mm for p in res.placements if p.row == 0)
        assert len(row0_xs) >= 11
        diffs = [row0_xs[i + 1] - row0_xs[i] for i in range(len(row0_xs) - 1)]
    else:
        first_x = min(p.x_mm for p in res.placements)
        col0_ys = sorted(p.y_mm for p in res.placements if abs(p.x_mm - first_x) < 1.0)
        assert len(col0_ys) >= 14
        diffs = [col0_ys[i + 1] - col0_ys[i] for i in range(len(col0_ys) - 1)]
    assert max(diffs) - min(diffs) < 0.5, f"Uneven spacing between pairs: diffs={diffs}"


def test_freeform_pair_180_asymmetric_l_shape_zero_overlap_with_gap() -> None:
    """Hình chữ L bất đối xứng với khe bế 2mm: lồng liên tục vẫn bảo đảm 0% chồng đè cả ngang, dọc và chéo."""
    l_shape = [
        [0.0, 0.0],
        [24.0, 0.0],
        [24.0, 46.0],
        [60.0, 46.0],
        [60.0, 70.0],
        [0.0, 70.0],
    ]
    req = LayoutCalculateRequest(
        sheet=SheetSpec(
            width_mm=330.0,
            height_mm=420.0,
            safe_box_mm=BoxMM(x=12.0, y=2.5, width=306.0, height=415.0),
        ),
        item=ItemSpec(
            shape="freeform",
            width_mm=60.0,
            height_mm=70.0,
            contour_polygon_mm=l_shape,
        ),
        gap_x_mm=2.0,
        gap_y_mm=2.0,
    )
    res = calculate_layout(req)
    assert res.selected_strategy == "freeform_pair_180"
    assert res.items_per_sheet >= 36
    _assert_zero_polygon_overlap(l_shape, res.placements, min_gap_mm=2.0)


def test_cut_path_normalizer_aligns_blade_direction_for_0_and_180_rotations_across_all_exports(
    tmp_path: Path,
) -> None:
    """
    Hồi quy lỗi lủng lỗ máy bế drag-knife khi bình cặp 0° / 180°:
    - Với tem ruy-băng dài có góc lõm nhọn ở điểm bắt đầu gốc và có thể bị ngược chiều CCW,
      sau khi chuẩn hóa:
      1. Cả con 0° lẫn con 180° đều chạy cùng chiều CW trên mặt giấy.
      2. Điểm hạ dao & nhấc dao (start/end) của cả 2 con đều rơi vào giữa đoạn mượt nhất ở cạnh trên,
         tiếp tuyến đi vào và đi ra đều xuôi 1 hướng duy nhất (cos > 0.98, tuyệt đối không đảo ngược 180°).
      3. Đường cong tách bằng De Casteljau giữ nguyên biên dạng 100% (sai số hình học < 0.001 mm).
      4. File `.PLT` và `.SVG` xuất ra đều có vectơ khởi hành của con 0° và con 180° cùng hướng (dot > 0.95).
    """
    import math
    import re
    from app.features.imposition.schemas.export import ExportSheetItemSpec
    from app.features.imposition.schemas.item import BezierSegmentOut, BezierSubpathOut
    from app.features.imposition.schemas.layout import PlacementOut
    from app.features.imposition.services.export.cut_path_normalizer import (
        _cubic_derivative_and_curvature,
        _eval_cubic,
        _signed_area_top_left,
        resolve_sheet_cut_direction,
        transform_and_normalize_subpath,
        transform_local_point_mm,
    )
    from app.features.imposition.services.export.plt_svg_builder import build_plt_file, build_svg_file

    def _line(a: tuple[float, float], b: tuple[float, float]) -> BezierSegmentOut:
        return BezierSegmentOut(
            cp1=[a[0] + (b[0] - a[0]) / 3.0, a[1] + (b[1] - a[1]) / 3.0],
            cp2=[a[0] + (b[0] - a[0]) * 2.0 / 3.0, a[1] + (b[1] - a[1]) * 2.0 / 3.0],
            end=[b[0], b[1]],
        )

    # Tem ruy-băng 140 × 36 mm bắt đầu tại đúng góc lõm nhọn dưới-trái (25, 34) và cố ý đi ngược chiều CCW
    pts = [
        (25.0, 34.0),  # góc lõm nhọn dưới-trái (điểm hạ dao xấu)
        (115.0, 35.0),
        (138.0, 28.0),
        (128.0, 18.0),
        (138.0, 8.0),
        (115.0, 2.0),  # cạnh trên mượt dài
        (25.0, 2.0),
        (2.0, 10.0),
        (12.0, 18.0),
        (2.0, 28.0),
    ]
    segs = [_line(pts[i], pts[(i + 1) % len(pts)]) for i in range(len(pts))]
    raw_sp = BezierSubpathOut(start=[pts[0][0], pts[0][1]], segments=segs, closed=True)

    pl_0 = PlacementOut(
        index=0, x_mm=20.0, y_mm=20.0, width_mm=140.0, height_mm=36.0,
        center_x_mm=90.0, center_y_mm=38.0, rotation_deg=0.0, row=0, col=0, cut_order=1,
    )
    pl_180 = PlacementOut(
        index=1, x_mm=20.0, y_mm=60.0, width_mm=140.0, height_mm=36.0,
        center_x_mm=90.0, center_y_mm=78.0, rotation_deg=180.0, row=1, col=0, cut_order=2,
    )

    sheet = ExportSheetItemSpec(
        label="Ribbon Test",
        copies=1,
        image_path="unused.png",
        artwork_width_mm=140.0,
        artwork_height_mm=36.0,
        cut_width_mm=140.0,
        cut_height_mm=36.0,
        bezier_paths=[raw_sp],
        placements=[pl_0, pl_180],
    )
    target_dir = resolve_sheet_cut_direction(sheet)
    assert target_dir == (1.0, 0.0)

    for pl in (pl_0, pl_180):
        norm = transform_and_normalize_subpath(raw_sp, 140.0, 36.0, pl, target_dir=target_dir)
        assert norm is not None
        assert norm.closed is True
        # 1. Cả 2 con đều thuận chiều kim đồng hồ CW trên mặt giấy
        assert _signed_area_top_left(norm.segments) > 0.0

        # 2. Tiếp tuyến khởi hành (t=0 của đoạn đầu) và kết thúc (t=1 của đoạn cuối) đều xuôi +X (cos > 0.98)
        ent_tx, ent_ty, _, _ = _cubic_derivative_and_curvature(norm.segments[0], 0.0)
        ext_tx, ext_ty, _, _ = _cubic_derivative_and_curvature(norm.segments[-1], 1.0)
        assert ent_tx > 0.98 and abs(ent_ty) < 0.2
        assert ext_tx > 0.98 and abs(ext_ty) < 0.2

        # Điểm hạ dao nằm ở nửa trên (cạnh mượt dài), không rơi vào góc lõm dưới
        assert norm.start[1] < pl.y_mm + pl.height_mm * 0.35

        # 3. Bảo toàn biên dạng chính xác (điểm start mới phải nằm đúng trên 1 cạnh của đa giác gốc sau xoay)
        rot_pts = [transform_local_point_mm(x, y, 140.0, 36.0, pl) for x, y in pts]
        sx, sy = _eval_cubic(norm.segments[0], 0.0)
        min_edge_dist = float("inf")
        for i in range(len(rot_pts)):
            ax, ay = rot_pts[i]
            bx, by = rot_pts[(i + 1) % len(rot_pts)]
            abx, aby = bx - ax, by - ay
            t_proj = max(0.0, min(1.0, ((sx - ax) * abx + (sy - ay) * aby) / max(abx * abx + aby * aby, 1e-9)))
            d = math.hypot(sx - (ax + t_proj * abx), sy - (ay + t_proj * aby))
            min_edge_dist = min(min_edge_dist, d)
        assert min_edge_dist < 0.001

    # 4. Kiểm chứng trực tiếp trên file .PLT và .SVG xuất ra
    plt_path = tmp_path / "ribbon.plt"
    svg_path = tmp_path / "ribbon.svg"
    _, cut_count = build_plt_file(sheet, 330.0, 420.0, {}, plt_path)
    build_svg_file(sheet, 330.0, 420.0, [], svg_path)
    assert cut_count == 2

    plt_text = plt_path.read_text(encoding="latin1")
    cmds = re.findall(r"PU(-?\d+),(-?\d+);PD(-?\d+),(-?\d+)", plt_text)
    assert len(cmds) == 2
    vecs = []
    for x0, y0, x1, y1 in cmds:
        vx, vy = int(x1) - int(x0), int(y1) - int(y0)
        mag = math.hypot(vx, vy)
        assert mag > 10.0
        vecs.append((vx / mag, vy / mag))
    dot = vecs[0][0] * vecs[1][0] + vecs[0][1] * vecs[1][1]
    assert dot > 0.95, f"PLT start vectors reversed/misaligned: vecs={vecs}, dot={dot:.3f}"
    assert svg_path.read_text(encoding="utf-8").count("<path ") == 2


def test_shared_grid_cutlines_merge_edges_respect_bon_keepouts_and_export_all_formats(
    export_env: Path,
) -> None:
    """
    Kiểm chứng tính năng Đường bế liền (`shared_grid`) + Cắt quá mép đầu ngoài (`cutline_overcut_mm`):
    - Lưới chữ nhật 50 × 50 mm, khe 0×0 mm trên khổ 330×420 (kèm 4 dấu bon đen ở 4 góc):
      1. Rút gọn từ 48 hình vuông rời (192 đoạn) xuống đúng `(R+1) + (C+1) = 9 + 7 = 16` nét thẳng liền mạch,
         0 nét bị cắt đúp 2 lần.
      2. Toàn bộ đường ngang xuất trước (trái → phải `x2 > x1`), toàn bộ đường dọc xuất sau (trên → dưới `y2 > y1`).
      3. `cutline_overcut_mm = 2.0` kéo dài đầu mép ngoài nhưng tuyệt đối không cắt vào 4 dấu bon đen.
      4. Xuất đồng bộ sang PDF (`Cut Layer`), Illustrator native (`Cut Layer`), `.PLT` và `.SVG` với đúng 16 nét.
    """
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
            safe_box_mm=BoxMM(x=2.5, y=2.5, width=325.0, height=415.0),
            keepout_rects_mm=keepouts,
        ),
        item=ItemSpec(shape="rectangle", width_mm=50.0, height_mm=50.0),
        gap_x_mm=0.0,
        gap_y_mm=0.0,
        layout_mode="grid_0",
        cutline_style="shared_grid",
        cutline_overcut_mm=2.0,
    )
    res = calculate_layout(req)

    assert res.cutline_style == "shared_grid"
    assert res.cutline_overcut_mm == 2.0
    assert res.items_per_sheet == 48  # 6 cột × 8 hàng
    # Đúng (8 + 1) đường ngang + (6 + 1) đường dọc = 16 nét liền (thay vì 48 vòng = 192 đoạn!)
    assert len(res.shared_cut_lines) == 16

    horizontals = [ln for ln in res.shared_cut_lines if ln.orientation == "horizontal"]
    verticals = [ln for ln in res.shared_cut_lines if ln.orientation == "vertical"]
    assert len(horizontals) == 9
    assert len(verticals) == 7

    # Toàn bộ đường ngang đứng trước đường dọc; đường ngang chạy trái → phải, đường dọc chạy trên → dưới
    assert res.shared_cut_lines[:9] == horizontals
    assert res.shared_cut_lines[9:] == verticals
    assert all(ln.x2_mm > ln.x1_mm and abs(ln.y2_mm - ln.y1_mm) < 1e-3 for ln in horizontals)
    assert all(ln.y2_mm > ln.y1_mm and abs(ln.x2_mm - ln.x1_mm) < 1e-3 for ln in verticals)

    # Kiểm chứng overcut có kéo dài ngoài khung tem nhưng tuyệt đối không đâm vào 4 dấu bon đen
    used = res.used_bbox_mm
    assert used is not None
    # Hàng giữa (không vướng dấu bon) phải được kéo dài đủ 2.0 mm ở 2 đầu
    mid_h = horizontals[4]
    assert mid_h.x1_mm <= used.x - 1.9
    assert mid_h.x2_mm >= (used.x + used.width) + 1.9

    for ln in res.shared_cut_lines:
        assert ln.x1_mm >= 0.49 and ln.x2_mm <= 329.51
        assert ln.y1_mm >= 0.49 and ln.y2_mm <= 419.51
        for k in keepouts:
            # Không đoạn cắt nào cắt ngang xuyên vào hình chữ nhật dấu bon đen
            seg_min_x, seg_max_x = min(ln.x1_mm, ln.x2_mm), max(ln.x1_mm, ln.x2_mm)
            seg_min_y, seg_max_y = min(ln.y1_mm, ln.y2_mm), max(ln.y1_mm, ln.y2_mm)
            overlaps_k = (
                seg_max_x > k.x + 0.05
                and seg_min_x < k.x + k.width - 0.05
                and seg_max_y > k.y + 0.05
                and seg_min_y < k.y + k.height - 0.05
            )
            assert not overlaps_k, f"Shared cutline {ln} hit bon keepout {k}"

    # Xuất thật sang PDF + Illustrator + PLT + SVG qua API `/exports/generate`
    client = TestClient(create_app())
    headers = {"X-Internal-Token": "export-secret-token"}
    exp_res = client.post(
        "/api/imposition/exports/generate",
        headers=headers,
        json={
            "sheet_width_mm": 330.0,
            "sheet_height_mm": 420.0,
            "template_pdf_path": "templates/bon-330x420-malibu.pdf",
            "sheets": [
                {
                    "label": "Shared Grid 50x50",
                    "copies": 1,
                    "image_path": "uploads/mau_a.png",
                    "artwork_width_mm": 50.0,
                    "artwork_height_mm": 50.0,
                    "cut_width_mm": 50.0,
                    "cut_height_mm": 50.0,
                    "placements": [p.model_dump() for p in res.placements],
                    "cutline_style": "shared_grid",
                    "cutline_overcut_mm": 2.0,
                    "shared_cut_lines": [ln.model_dump() for ln in res.shared_cut_lines],
                }
            ],
            "output_pdf_path": "exports/shared/grid.pdf",
            "output_plt_path": "exports/shared/grid.plt",
            "output_svg_path": "exports/shared/grid.svg",
        },
    )
    assert exp_res.status_code == 200
    body = exp_res.json()
    assert body["total_cut_paths"] == 16
    plt_text = (export_env / "exports/shared/grid.plt").read_text(encoding="latin1")
    assert plt_text.count(";PD") == 16
    svg_text = (export_env / "exports/shared/grid.svg").read_text(encoding="utf-8")
    assert svg_text.count("<line ") == 16
