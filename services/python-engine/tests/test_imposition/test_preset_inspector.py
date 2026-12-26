"""Kiểm thử Task I3 (Python side): POST /presets/inspect đọc phôi PDF bon & PLT mẫu Malibu Print."""

from __future__ import annotations

import shutil
from pathlib import Path

import pytest
from fastapi.testclient import TestClient

from app.main import create_app

REPO_BON_PDF = Path(__file__).resolve().parents[4] / "storage" / "app" / "imposition" / "templates" / "bon-330x420-malibu.pdf"
SAMPLE_PLT = (
    "PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;"
    "PU1483,1080;PD1481,1011,1472,944,1483,1080;"
    "PU2963,1940;PD2960,1871,2952,1804,2963,1940;PU;!PG;"
)


@pytest.fixture()
def preset_env(tmp_path: Path, monkeypatch: pytest.MonkeyPatch) -> Path:
    jail = tmp_path / "imposition"
    tpl_dir = jail / "templates"
    tpl_dir.mkdir(parents=True, exist_ok=True)
    shutil.copyfile(REPO_BON_PDF, tpl_dir / "bon-330x420.pdf")
    (tpl_dir / "sample-330x420.plt").write_text(SAMPLE_PLT, encoding="latin1")

    monkeypatch.delenv("IMPOSITION_ALLOWED_BASE_DIR", raising=False); monkeypatch.setenv("PYTHON_ENGINE_ALLOWED_BASE_DIRS", str(jail))
    monkeypatch.delenv("IMPOSITION_ENGINE_TOKEN", raising=False); monkeypatch.setenv("PYTHON_ENGINE_TOKEN", "preset-token-001")
    return jail


def test_presets_inspect_reads_malibu_pdf_and_plt_accurately(preset_env: Path) -> None:
    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/presets/inspect",
        headers={"X-Internal-Token": "preset-token-001"},
        json={
            "template_pdf_path": "templates/bon-330x420.pdf",
            "template_plt_path": "templates/sample-330x420.plt",
            "extract_clean_pdf_path": "templates/bon-330x420-clean.pdf",
        },
    )

    assert res.status_code == 200
    body = res.json()
    assert body["ok"] is True
    assert abs(body["width_mm"] - 330.0) < 0.05
    assert abs(body["height_mm"] - 420.0) < 0.05
    assert len(body["marks"]) == 4
    assert body["marks"][0]["corner"] == "top_left"
    assert abs(body["marks"][0]["x_mm"] - 9.0) < 0.05
    assert abs(body["marks"][0]["y_mm"] - 9.0) < 0.05
    assert abs(body["marks"][0]["diameter_mm"] - 5.0) < 0.05

    assert body["safe_box_mm"] == {"x": 2.5, "y": 2.5, "width": 325.0, "height": 415.0}
    assert body["margins_mm"] == {
        "top_mm": 2.5,
        "right_mm": 2.5,
        "bottom_mm": 2.5,
        "left_mm": 2.5,
    }
    assert body["keepout_rects_mm"] == [
        {"x": 2.5, "y": 6.0, "width": 9.5, "height": 6.0},
        {"x": 318.0, "y": 6.0, "width": 9.5, "height": 6.0},
        {"x": 2.5, "y": 408.0, "width": 9.5, "height": 6.0},
        {"x": 318.0, "y": 408.0, "width": 9.5, "height": 6.0},
    ]
    assert body["cut_layer_config"]["has_ocg_cut_layer"] is True
    assert body["cut_layer_config"]["has_ocg_mark_layer"] is True
    assert body["cut_layer_config"]["has_ocg_assist_layer"] is True

    plt = body["plt_profile"]
    assert plt["units_per_mm"] == 40.0
    assert plt["sheet_width_mm"] == 330.0
    assert plt["sheet_height_mm"] == 420.0
    assert plt["mark_span_width_mm"] == 312.0
    assert plt["mark_span_height_mm"] == 402.0
    assert plt["header_raw"] == "PS16800,13200,360,360,4,200;MD0,0,16080,12480,4;IN;PA;SP1;SP2;"
    assert plt["footer_raw"] == "PU;!PG;"
    assert plt["sample_cut_paths"] == 2

    assert body["clean_pdf_path"] == "templates/bon-330x420-clean.pdf"
    assert (preset_env / "templates" / "bon-330x420-clean.pdf").exists()
    assert body["warnings"] == []


def test_presets_inspect_blocks_path_traversal(preset_env: Path) -> None:
    client = TestClient(create_app())
    res = client.post(
        "/api/imposition/presets/inspect",
        headers={"X-Internal-Token": "preset-token-001"},
        json={"template_pdf_path": "../../.env"},
    )
    assert res.status_code == 403
