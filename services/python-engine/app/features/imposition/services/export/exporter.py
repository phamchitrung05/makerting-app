"""Điều phối endpoint `POST /exports/generate` xuất trọn bộ PDF đa Layer + PLT + SVG."""

from __future__ import annotations

import time

from app.core.config import get_settings
from app.features.imposition.schemas.export import ExportGenerateRequest, ExportGenerateResponse
from app.core.security import resolve_safe_path
from app.features.imposition.services.export.pdf_builder import build_production_pdf
from app.features.imposition.services.export.plt_svg_builder import build_plt_file, build_svg_file


def generate_production_exports(request: ExportGenerateRequest) -> ExportGenerateResponse:
    started = time.perf_counter()
    settings = get_settings()

    template_pdf = (
        resolve_safe_path(request.template_pdf_path, must_exist=True)
        if request.template_pdf_path and request.template_pdf_path.strip()
        else None
    )

    pdf_out = resolve_safe_path(request.output_pdf_path, must_exist=False)
    pdf_size, total_cuts, form_count = build_production_pdf(
        sheets=request.sheets,
        sheet_width_mm=request.sheet_width_mm,
        sheet_height_mm=request.sheet_height_mm,
        template_pdf_path=template_pdf,
        cut_layer_config=request.cut_layer_config,
        marks=request.marks,
        output_path=pdf_out,
    )
    pdf_rel = pdf_out.relative_to(settings.allowed_base_dir).as_posix()

    # Xuất PLT & SVG cho mặt cắt chuẩn (tờ đầu tiên đại diện chung layout kích thước)
    primary_sheet = request.sheets[0]

    plt_rel: str | None = None
    plt_size: int | None = None
    if request.output_plt_path and request.output_plt_path.strip():
        plt_out = resolve_safe_path(request.output_plt_path, must_exist=False)
        plt_size, _plt_cuts = build_plt_file(
            sheet=primary_sheet,
            sheet_width_mm=request.sheet_width_mm,
            sheet_height_mm=request.sheet_height_mm,
            plt_profile=request.plt_profile,
            output_path=plt_out,
        )
        plt_rel = plt_out.relative_to(settings.allowed_base_dir).as_posix()

    svg_rel: str | None = None
    svg_size: int | None = None
    if request.output_svg_path and request.output_svg_path.strip():
        svg_out = resolve_safe_path(request.output_svg_path, must_exist=False)
        svg_size = build_svg_file(
            sheet=primary_sheet,
            sheet_width_mm=request.sheet_width_mm,
            sheet_height_mm=request.sheet_height_mm,
            marks=request.marks,
            output_path=svg_out,
        )
        svg_rel = svg_out.relative_to(settings.allowed_base_dir).as_posix()

    elapsed_ms = round((time.perf_counter() - started) * 1000.0, 2)

    return ExportGenerateResponse(
        ok=True,
        elapsed_ms=elapsed_ms,
        pdf_path=pdf_rel,
        pdf_size_bytes=pdf_size,
        plt_path=plt_rel,
        plt_size_bytes=plt_size,
        svg_path=svg_rel,
        svg_size_bytes=svg_size,
        page_count=len(request.sheets),
        total_cut_paths=total_cuts,
        form_xobject_count=form_count,
    )
