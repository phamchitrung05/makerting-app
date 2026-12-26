"""APIRouter cho feature Bình bài In ấn (`imposition`)."""

from __future__ import annotations

from fastapi import APIRouter, HTTPException, status

from app.core.security import PathSecurityError
from app.features.imposition.schemas.export import ExportGenerateRequest, ExportGenerateResponse
from app.features.imposition.schemas.item import ItemAnalyzeRequest, ItemAnalyzeResponse
from app.features.imposition.schemas.layout import LayoutCalculateRequest, LayoutCalculateResponse
from app.features.imposition.schemas.preset import PresetInspectRequest, PresetInspectResponse
from app.features.imposition.services.export.exporter import generate_production_exports
from app.features.imposition.services.export.preset_inspector import inspect_preset_files
from app.features.imposition.services.items.analyzer import analyze_item_image
from app.features.imposition.services.nesting.calculator import calculate_layout

router = APIRouter(tags=["imposition"])


@router.post("/api/imposition/layout/calculate", response_model=LayoutCalculateResponse)
def layout_calculate(payload: LayoutCalculateRequest) -> LayoutCalculateResponse:
    return calculate_layout(payload)


@router.post("/api/imposition/presets/inspect", response_model=PresetInspectResponse)
def presets_inspect(payload: PresetInspectRequest) -> PresetInspectResponse:
    try:
        return inspect_preset_files(payload)
    except PathSecurityError as exc:
        raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
    except FileNotFoundError as exc:
        raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc
    except ValueError as exc:
        raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc


@router.post("/api/imposition/items/analyze", response_model=ItemAnalyzeResponse)
def items_analyze(payload: ItemAnalyzeRequest) -> ItemAnalyzeResponse:
    try:
        return analyze_item_image(payload)
    except PathSecurityError as exc:
        raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
    except FileNotFoundError as exc:
        raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc
    except ValueError as exc:
        raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc


@router.post("/api/imposition/exports/generate", response_model=ExportGenerateResponse)
def exports_generate(payload: ExportGenerateRequest) -> ExportGenerateResponse:
    try:
        return generate_production_exports(payload)
    except PathSecurityError as exc:
        raise HTTPException(status_code=status.HTTP_403_FORBIDDEN, detail=str(exc)) from exc
    except FileNotFoundError as exc:
        raise HTTPException(status_code=status.HTTP_404_NOT_FOUND, detail=str(exc)) from exc
    except ValueError as exc:
        raise HTTPException(status_code=status.HTTP_422_UNPROCESSABLE_ENTITY, detail=str(exc)) from exc
