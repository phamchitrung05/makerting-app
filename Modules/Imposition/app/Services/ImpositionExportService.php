<?php

namespace Modules\Imposition\Services;

use Illuminate\Support\Str;
use Modules\Imposition\Adapters\ImpositionExportTaskCenterAdapter;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Jobs\GenerateImpositionExportJob;
use Modules\Imposition\Models\ImpositionItem;
use Modules\Imposition\Models\ImpositionProject;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\TaskCenter\DTOs\TaskProgressUpdateDto;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối xuất file sản xuất PDF đa Layer +
 * `.PLT` + `.SVG` thông qua Queue `GenerateImpositionExportJob` và theo
 * dõi tiến trình realtime trên `TaskCenter`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionEngineClient` và `ImpositionProjectService`.
 * - dispatchExport(): tạo bản ghi `TaskCenter`, chuyển trạng thái `exporting` & đẩy Job lên Queue.
 * - executeExport(): chạy thực tế pipeline xuất file bên trong Worker Job và báo progress về TaskCenter.
 * - buildSheetsPayload(): đóng gói danh sách trang tách theo từng mẫu A/B/C gửi Python `/exports/generate`.
 * =====================================================================
 */
class ImpositionExportService
{
    /**
     * CHỨC NĂNG: Tiêm HTTP client Python Engine và project service.
     * INPUT : ImpositionEngineClient, ImpositionProjectService. OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionEngineClient $engineClient,
        private readonly ImpositionProjectService $projectService,
    ) {}

    /**
     * CHỨC NĂNG: Khởi tạo task trên `TaskCenter` (nếu có), đánh dấu phiên bình `exporting`
     *            và dispatch `GenerateImpositionExportJob` lên hàng đợi.
     * INPUT : ImpositionProject $project, ?int $initiatedBy.
     * OUTPUT: array{task_run_id: ?string, project: ImpositionProject}.
     * SIDE EFFECT: ghi `system_task_runs`, cập nhật DB và đẩy Job lên Queue.
     *
     * @return array{task_run_id: ?string, project: ImpositionProject}
     */
    public function dispatchExport(ImpositionProject $project, ?int $initiatedBy = null): array
    {
        $project->loadMissing(['sheetPreset', 'items']);
        if ($project->sheetPreset === null) {
            throw new RuntimeException('Phiên bình chưa gắn phôi khổ giấy.');
        }

        // Chốt chặn Preflight phía server: không cho xuất PDF/PLT khi mẫu còn lỗi chặn xuất
        foreach ($project->items as $item) {
            $val = is_array($item->cutline_validation_json) ? $item->cutline_validation_json : null;
            if ($val !== null && (($val['valid'] ?? true) === false || ! empty($val['blocking_errors']))) {
                $firstMsg = (string) ($val['blocking_errors'][0]['message'] ?? 'Đường bế không hợp lệ.');
                throw new RuntimeException("Mẫu \"{$item->label}\" đang có lỗi Preflight chặn xuất: {$firstMsg}");
            }
        }

        $taskRunId = null;
        if (interface_exists(TaskTrackerContract::class) && app()->bound(TaskTrackerContract::class)) {
            /** @var TaskTrackerContract $tracker */
            $tracker = app(TaskTrackerContract::class);
            $adapter = new ImpositionExportTaskCenterAdapter();
            $taskRun = $tracker->create(new CreateTaskRunDto(
                dedupeKey: 'imposition_export_' . $project->id . '_' . now()->format('YmdHis') . '_' . Str::lower(Str::random(4)),
                module: ImpositionExportTaskCenterAdapter::MODULE,
                taskType: ImpositionExportTaskCenterAdapter::TASK_TYPE,
                title: $adapter->formatTitle([
                    'project_code'  => $project->code,
                    'project_title' => $project->title,
                ]),
                taskableType: $project->getMorphClass(),
                taskableId: (string) $project->id,
                initiatedBy: $initiatedBy,
                meta: [
                    'project_id'   => (int) $project->id,
                    'project_code' => (string) $project->code,
                ],
            ));
            $taskRunId = (string) $taskRun->id;
        }

        $project->update([
            'status'     => ImpositionProjectStatus::Exporting->value,
            'last_error' => null,
        ]);

        GenerateImpositionExportJob::dispatch((int) $project->id, $taskRunId);

        return [
            'task_run_id' => $taskRunId,
            'project'     => $project->fresh(['sheetPreset', 'items']),
        ];
    }

    /**
     * CHỨC NĂNG: Thực thi xuất trọn bộ `.pdf` + `.plt` + `.svg` trong Worker Job và cập nhật `TaskCenter`.
     * INPUT : int $projectId, ?string $taskRunId. OUTPUT: ImpositionProject.
     * SIDE EFFECT: gọi Python Engine, ghi file sản xuất, cập nhật DB & `system_task_runs`.
     */
    public function executeExport(int $projectId, ?string $taskRunId = null): ImpositionProject
    {
        $project = ImpositionProject::query()->with(['sheetPreset', 'items'])->findOrFail($projectId);
        $tracker = (interface_exists(TaskTrackerContract::class) && app()->bound(TaskTrackerContract::class))
            ? app(TaskTrackerContract::class)
            : null;

        if ($tracker !== null && $taskRunId !== null) {
            $tracker->start($taskRunId);
            $tracker->progress($taskRunId, new TaskProgressUpdateDto(15, 'Đang tính toán tọa độ bình bài...'));
        }

        try {
            $cachedLayout = is_array(data_get($project->layout_result_json, 'last_layout'))
                ? data_get($project->layout_result_json, 'last_layout')
                : [];
            $cachedPlacements = is_array($cachedLayout['placements'] ?? null) ? $cachedLayout['placements'] : [];
            $savedSig = (string) data_get($project->layout_result_json, 'layout_signature', '');
            $currentSig = $this->projectService->computeLayoutSignature($project);

            if ($cachedPlacements !== [] && $savedSig !== '' && hash_equals($savedSig, $currentSig)) {
                $layout = $cachedLayout;
                $placements = $cachedPlacements;
            } else {
                $preview = $this->projectService->previewLayout($project);
                $project = $preview['project'];
                $layout = $preview['layout'];
                $placements = is_array($layout['placements'] ?? null) ? $layout['placements'] : [];
            }

            if ($placements === []) {
                throw new RuntimeException('Không xếp được con tem nào trên khổ giấy hiện tại.');
            }

            if ($tracker !== null && $taskRunId !== null) {
                $tracker->progress($taskRunId, new TaskProgressUpdateDto(45, 'Đang dựng PDF đa Layer (Form XObject) & file cắt PLT...'));
            }

            $preset = $project->sheetPreset;
            $exportsSubdir = trim((string) config('imposition.storage.exports_subdir', 'exports'), '/\\');
            $outBase = "{$exportsSubdir}/{$project->code}";

            $sheetsPayload = $this->buildSheetsPayload($project, $placements, $layout, $outBase);

            $exportRes = $this->engineClient->generateExport([
                'sheet_width_mm'    => (float) $preset->width_mm,
                'sheet_height_mm'   => (float) $preset->height_mm,
                'template_pdf_path' => $preset->template_pdf_path ?: null,
                'plt_profile'       => is_array($preset->plt_profile_json) ? $preset->plt_profile_json : [],
                'cut_layer_config'  => is_array($preset->cut_layer_config_json) ? $preset->cut_layer_config_json : [],
                'marks'             => is_array($preset->marks_json) ? $preset->marks_json : [],
                'sheets'            => $sheetsPayload,
                'output_pdf_path'   => "{$outBase}/{$project->code}.pdf",
                'output_plt_path'   => "{$outBase}/{$project->code}.plt",
                'output_svg_path'   => "{$outBase}/{$project->code}.svg",
            ]);

            $layoutJson = is_array($project->layout_result_json) ? $project->layout_result_json : [];
            $sheetPdfs = is_array($exportRes['sheet_pdfs'] ?? null) ? $exportRes['sheet_pdfs'] : [];
            $itemExports = [];
            foreach ($sheetPdfs as $idx => $sp) {
                if (! is_array($sp) || empty($sp['pdf_path'])) {
                    continue;
                }
                $label = (string) ($sp['label'] ?? ('Mẫu ' . ($idx + 1)));
                $copies = max(1, (int) ($sp['copies'] ?? 1));
                $slug = Str::slug($label) ?: ('mau-' . ($idx + 1));
                $itemExports[] = [
                    'item_id'    => isset($sp['item_id']) && is_numeric($sp['item_id']) ? (int) $sp['item_id'] : null,
                    'label'      => $label,
                    'copies'     => $copies,
                    'pdf_path'   => (string) $sp['pdf_path'],
                    'size_bytes' => (int) ($sp['pdf_size_bytes'] ?? 0),
                    'filename'   => count($sheetPdfs) > 1
                        ? "{$project->code}-{$slug}-{$copies}to.pdf"
                        : "{$project->code}.pdf",
                ];
            }
            $layoutJson['item_exports'] = $itemExports;

            $project->update([
                'export_pdf_path'    => (string) ($exportRes['pdf_path'] ?? "{$outBase}/{$project->code}.pdf"),
                'export_plt_path'    => isset($exportRes['plt_path']) ? (string) $exportRes['plt_path'] : null,
                'export_svg_path'    => isset($exportRes['svg_path']) ? (string) $exportRes['svg_path'] : null,
                'layout_result_json' => $layoutJson,
                'status'             => ImpositionProjectStatus::Exported->value,
                'last_error'         => null,
            ]);

            if ($tracker !== null && $taskRunId !== null) {
                $tracker->complete($taskRunId, [
                    'project_id'       => (int) $project->id,
                    'project_code'     => (string) $project->code,
                    'page_count'       => (int) ($exportRes['page_count'] ?? 1),
                    'total_cut_paths'  => (int) ($exportRes['total_cut_paths'] ?? 0),
                    'pdf_size_bytes'   => (int) ($exportRes['pdf_size_bytes'] ?? 0),
                ]);
            }

            return $project->fresh(['sheetPreset', 'items']);
        } catch (Throwable $e) {
            $project->update([
                'status'     => ImpositionProjectStatus::Failed->value,
                'last_error' => $e->getMessage(),
            ]);

            if ($tracker !== null && $taskRunId !== null) {
                $tracker->fail($taskRunId, 'IMPOSITION_EXPORT_FAILED', $e->getMessage());
            }

            throw $e;
        }
    }

    /**
     * CHỨC NĂNG: Dựng danh sách trang `sheets` (mỗi mẫu A/B/C 1 trang tách riêng kèm đường bế & Form XObject).
     * INPUT : ImpositionProject $project, list<array<string, mixed>> $placements, array<string, mixed> $layout.
     * OUTPUT: list<array<string, mixed>>. SIDE EFFECT: không.
     *
     * @param  list<array<string, mixed>>  $placements
     * @param  array<string, mixed>  $layout
     * @return list<array<string, mixed>>
     */
    private function buildSheetsPayload(ImpositionProject $project, array $placements, array $layout, string $outBase = ''): array
    {
        $itemsMeta = is_array(data_get($project->layout_result_json, 'items_meta'))
            ? data_get($project->layout_result_json, 'items_meta')
            : [];
        $itemsPerSheet = max(1, (int) ($layout['items_per_sheet'] ?? count($placements)));

        $cutlineStyle = (string) ($layout['cutline_style'] ?? ($project->cutline_style ?: 'per_item'));
        $cutlineOvercutMm = (float) ($layout['cutline_overcut_mm'] ?? ($project->cutline_overcut_mm ?? 0.0));
        $sharedCutLines = is_array($layout['shared_cut_lines'] ?? null) ? array_values($layout['shared_cut_lines']) : [];

        if ($project->items->isEmpty()) {
            return [[
                'label'              => (string) $project->title,
                'copies'             => 1,
                'image_path'         => null,
                'artwork_width_mm'   => (float) $project->width_mm,
                'artwork_height_mm'  => (float) $project->height_mm,
                'cut_width_mm'       => (float) $project->width_mm,
                'cut_height_mm'      => (float) $project->height_mm,
                'bleed_pad_mm'       => 0.0,
                'bezier_paths'       => [],
                'placements'         => $placements,
                'cutline_style'      => $cutlineStyle,
                'cutline_overcut_mm' => $cutlineOvercutMm,
                'shared_cut_lines'   => $sharedCutLines,
            ]];
        }

        $totalItems = $project->items->count();

        return $project->items->values()->map(static function (ImpositionItem $it, int $idx) use ($itemsMeta, $itemsPerSheet, $placements, $project, $outBase, $totalItems, $cutlineStyle, $cutlineOvercutMm, $sharedCutLines): array {
            $meta = is_array($itemsMeta[(string) $it->id] ?? null) ? $itemsMeta[(string) $it->id] : [];
            $bleedPath = isset($meta['print_bleed_path']) && trim((string) $meta['print_bleed_path']) !== ''
                ? (string) $meta['print_bleed_path']
                : null;
            $imagePath = $bleedPath ?: ($it->processed_path ?: $it->original_path);
            $copies = (int) ceil(max(1, (int) $it->quantity) / $itemsPerSheet);

            // Khi có từ 2 mẫu trở lên: tách mỗi mẫu thành 1 file PDF 1-Artboard 6-layer độc lập (không gộp)
            $itemPdfPath = null;
            if ($outBase !== '') {
                if ($totalItems === 1) {
                    $itemPdfPath = "{$outBase}/{$project->code}.pdf";
                } else {
                    $slug = Str::slug((string) $it->label) ?: ('mau-' . ($idx + 1));
                    $slug = Str::limit($slug, 48, '');
                    $itemPdfPath = "{$outBase}/{$project->code}-item{$it->id}-{$slug}.pdf";
                }
            }

            return [
                'item_id'           => (int) $it->id,
                'label'             => (string) $it->label,
                'copies'            => $copies,
                'output_pdf_path'   => $itemPdfPath,
                'image_path'        => $imagePath,
                'artwork_width_mm'  => (float) ($meta['artwork_width_mm'] ?? $project->width_mm),
                'artwork_height_mm' => (float) ($meta['artwork_height_mm'] ?? $project->height_mm),
                'cut_width_mm'      => (float) ($meta['cut_width_mm'] ?? $project->width_mm),
                'cut_height_mm'     => (float) ($meta['cut_height_mm'] ?? $project->height_mm),
                'bleed_mm'          => $bleedPath === null ? (float) $project->bleed_mm : 0.0,
                'bleed_pad_mm'      => $bleedPath !== null ? (float) ($meta['bleed_pad_mm'] ?? 0.0) : 0.0,
                'bezier_paths'       => is_array($meta['bezier_paths'] ?? null) ? $meta['bezier_paths'] : [],
                'placements'         => $placements,
                'cutline_style'      => $cutlineStyle,
                'cutline_overcut_mm' => $cutlineOvercutMm,
                'shared_cut_lines'   => $sharedCutLines,
            ];
        })->values()->all();
    }
}
