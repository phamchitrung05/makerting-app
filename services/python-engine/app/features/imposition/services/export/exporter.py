"""Điều phối endpoint `POST /exports/generate` xuất trọn bộ PDF đa Layer + PLT + SVG."""

from __future__ import annotations

import time

from PIL import Image

from app.core.config import EngineSettings, get_settings
from app.core.security import resolve_safe_path
from app.features.imposition.schemas.export import (
    ExportGenerateRequest,
    ExportGenerateResponse,
    ExportSheetItemSpec,
    SheetPdfExportOut,
)
from app.features.imposition.services.contour.offset_bleed import generate_outward_bleed_rgba
from app.features.imposition.services.export.pdf_builder import build_production_pdf
from app.features.imposition.services.export.plt_svg_builder import build_plt_file, build_svg_file
from app.features.imposition.services.items.analyzer import _fast_save_png, _load_rgba_image


def _materialize_lazy_bleed_sheets(
    sheets: list[ExportSheetItemSpec],
    settings: EngineSettings,
) -> list[ExportSheetItemSpec]:
    """
    Sinh ảnh Outward Bleed on-demand đúng lúc Xuất PDF (và tái sử dụng file cache theo
    `{processed_stem}_bleed_{bleed_mm}mm.png` nếu xuất lại) để thao tác Studio không tốn CPU tạo bleed thừa.
    """
    resolved: list[ExportSheetItemSpec] = []
    for sh in sheets:
        if sh.bleed_mm <= 0.01 or sh.bleed_pad_mm > 1e-4 or not sh.image_path or not sh.image_path.strip():
            resolved.append(sh)
            continue

        src_abs = resolve_safe_path(sh.image_path, must_exist=True)
        bleed_tag = f"{sh.bleed_mm:.2f}".replace(".", "p")
        bleed_target = src_abs.with_name(f"{src_abs.stem}_bleed_{bleed_tag}mm.png")

        if bleed_target.is_file() and bleed_target.stat().st_mtime_ns >= src_abs.stat().st_mtime_ns:
            # Tái sử dụng tức thì file bleed đã tính trước đó (chỉ đọc header kích thước PNG < 0.1 ms)
            with Image.open(src_abs) as src_im:
                trim_w = src_im.width
            mm_per_px = sh.artwork_width_mm / float(max(trim_w, 1))
            pad_px = max(1, int(round(sh.bleed_mm / max(mm_per_px, 1e-6))))
            actual_pad_mm = round(pad_px * mm_per_px, 4)
        else:
            rgba_src, _, _ = _load_rgba_image(src_abs, settings.max_image_pixels)
            bleed_rgba, actual_pad_mm = generate_outward_bleed_rgba(
                rgba_src,
                sh.artwork_width_mm,
                sh.artwork_height_mm,
                sh.bleed_mm,
            )
            _fast_save_png(bleed_rgba, bleed_target)

        bleed_rel = bleed_target.relative_to(settings.allowed_base_dir).as_posix()
        resolved.append(
            sh.model_copy(
                update={
                    "image_path": bleed_rel,
                    "bleed_pad_mm": actual_pad_mm,
                }
            )
        )

    return resolved


def generate_production_exports(request: ExportGenerateRequest) -> ExportGenerateResponse:
    started = time.perf_counter()
    settings = get_settings()

    template_pdf = (
        resolve_safe_path(request.template_pdf_path, must_exist=True)
        if request.template_pdf_path and request.template_pdf_path.strip()
        else None
    )

    prepared_sheets = _materialize_lazy_bleed_sheets(request.sheets, settings)

    separate_per_sheet = any(
        bool(s.output_pdf_path and s.output_pdf_path.strip()) for s in prepared_sheets
    )

    sheet_pdfs: list[SheetPdfExportOut] = []
    if separate_per_sheet:
        base_out = resolve_safe_path(request.output_pdf_path, must_exist=False)
        pdf_size = 0
        total_cuts = 0
        form_count = 0

        for idx, sheet in enumerate(prepared_sheets):
            if sheet.output_pdf_path and sheet.output_pdf_path.strip():
                sheet_out = resolve_safe_path(sheet.output_pdf_path, must_exist=False)
            else:
                sheet_out = resolve_safe_path(
                    base_out.with_name(f"{base_out.stem}_item{idx + 1}.pdf"),
                    must_exist=False,
                )

            s_size, s_cuts, s_forms = build_production_pdf(
                sheets=[sheet],
                sheet_width_mm=request.sheet_width_mm,
                sheet_height_mm=request.sheet_height_mm,
                template_pdf_path=template_pdf,
                cut_layer_config=request.cut_layer_config,
                marks=request.marks,
                output_path=sheet_out,
            )
            s_rel = sheet_out.relative_to(settings.allowed_base_dir).as_posix()
            sheet_pdfs.append(
                SheetPdfExportOut(
                    item_id=sheet.item_id,
                    label=sheet.label,
                    copies=sheet.copies,
                    pdf_path=s_rel,
                    pdf_size_bytes=s_size,
                    total_cut_paths=s_cuts,
                )
            )
            pdf_size += s_size
            total_cuts += s_cuts
            form_count += s_forms

        pdf_rel = sheet_pdfs[0].pdf_path
    else:
        pdf_out = resolve_safe_path(request.output_pdf_path, must_exist=False)
        pdf_size, total_cuts, form_count = build_production_pdf(
            sheets=prepared_sheets,
            sheet_width_mm=request.sheet_width_mm,
            sheet_height_mm=request.sheet_height_mm,
            template_pdf_path=template_pdf,
            cut_layer_config=request.cut_layer_config,
            marks=request.marks,
            output_path=pdf_out,
        )
        pdf_rel = pdf_out.relative_to(settings.allowed_base_dir).as_posix()
        first = prepared_sheets[0]
        sheet_pdfs.append(
            SheetPdfExportOut(
                item_id=first.item_id,
                label=first.label,
                copies=first.copies,
                pdf_path=pdf_rel,
                pdf_size_bytes=pdf_size,
                total_cut_paths=total_cuts,
            )
        )

    # Xuất PLT & SVG cho mặt cắt chuẩn (tờ đầu tiên đại diện chung layout kích thước)
    primary_sheet = prepared_sheets[0]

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
        sheet_pdfs=sheet_pdfs,
        plt_path=plt_rel,
        plt_size_bytes=plt_size,
        svg_path=svg_rel,
        svg_size_bytes=svg_size,
        page_count=len(request.sheets),
        total_cut_paths=total_cuts,
        form_xobject_count=form_count,
    )
