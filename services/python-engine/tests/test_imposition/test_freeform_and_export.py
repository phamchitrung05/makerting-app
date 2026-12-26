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
        # Trang 0 giữ luồng AI24 đã vá phân tách riêng từng Print Layer cho Mẫu 1 & Mẫu 2 + Cut/Mark/Assist/Extra Layer
        assert "/PieceInfo" in pdf.pages[0].obj
        assert "/PieceInfo" not in pdf.pages[1].obj
        for pno in range(2):
            page_obj = pdf.pages[pno].obj
            assert "/Thumb" not in page_obj
            xobjs = pdf.pages[pno]["/Resources"]["/XObject"]
            form_obj = xobjs[f"/FmItem{pno}"]
            assert str(form_obj["/Subtype"]) == "/Form"
            img_obj = form_obj["/Resources"]["/XObject"]["/Img0"]
            assert str(img_obj["/ColorSpace"][0]) == "/ICCBased"

        import io
        priv = pdf.pages[0].obj["/PieceInfo"]["/Illustrator"]["/Private"]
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
