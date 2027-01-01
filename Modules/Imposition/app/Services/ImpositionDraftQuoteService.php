<?php

namespace Modules\Imposition\Services;

use InvalidArgumentException;
use Modules\Imposition\Enums\ImpositionBgMode;
use Modules\Imposition\Enums\ImpositionShape;
use Modules\Imposition\Models\ImpositionProject;
use Modules\Imposition\Models\ImpositionSheetPreset;
use Modules\Settings\Services\AdminPathResolver;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối trọn gói luồng Agent phân tích ảnh
 * mẫu -> lưu phiên bình nháp (`ImpositionProject` trạng thái `layout_ready`)
 * -> tính chính xác số con/tờ & báo giá DC-A3 + 2 ảnh PNG duyệt khách.
 * =====================================================================
 *
 * Nguyên tắc an toàn sản xuất:
 * - CHỈ tính toán và lưu phiên bình nháp để nhân viên mở lên Studio kiểm tra
 *   rồi bấm xuất tay `.PDF/.PLT` khi khách chốt đơn (tránh rác file & tránh
 *   lệch số con giữa lúc báo giá và lúc in thật).
 * =====================================================================
 */
class ImpositionDraftQuoteService
{
    public function __construct(
        private readonly ImpositionProjectService $projectService,
        private readonly ImpositionPresetService $presetService,
        private readonly AdminPathResolver $adminPaths,
    ) {}

    /**
     * CHỨC NĂNG: Phân tích ảnh mẫu (hoặc cập nhật phiên nháp có sẵn theo `project_id`),
     *            bình bài thật trên đa giác đường bế, tính giá DC-A3 và sinh 2 ảnh PNG duyệt.
     * INPUT : array<string, mixed> $params, ?int $userId.
     * OUTPUT: array<string, mixed> (thông số phiên nháp, số con/tờ, giá, cảnh báo Preflight, URL 2 ảnh duyệt).
     * SIDE EFFECT: tạo/cập nhật `imposition_projects` + `imposition_items`, gọi Python Engine.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    public function analyzeImageAndPrepareDraftQuote(array $params, ?int $userId = null): array
    {
        $projectId = isset($params['project_id']) && is_numeric($params['project_id']) ? (int) $params['project_id'] : null;
        $imagePath = trim((string) ($params['image_path'] ?? ''));

        $project = $projectId !== null ? ImpositionProject::query()->with(['sheetPreset', 'items'])->find($projectId) : null;
        if ($project === null && $imagePath === '') {
            throw new InvalidArgumentException('Cần truyền `image_path` (ảnh mẫu) hoặc `project_id` của phiên bình nháp cần tính lại.');
        }

        $widthMm = (float) ($params['width_mm'] ?? ($project?->width_mm ?? 0));
        if ($widthMm <= 1.0) {
            throw new InvalidArgumentException('Chiều rộng tem (`width_mm`) phải lớn hơn 1 mm.');
        }

        $heightMm = isset($params['height_mm']) && is_numeric($params['height_mm']) && (float) $params['height_mm'] > 1.0
            ? (float) $params['height_mm']
            : null;
        $offsetMm = isset($params['offset_mm']) && is_numeric($params['offset_mm']) ? (float) $params['offset_mm'] : ($project?->offset_mm ?? 1.0);
        $bleedMm = isset($params['bleed_mm']) && is_numeric($params['bleed_mm']) ? (float) $params['bleed_mm'] : ($project?->bleed_mm ?? 0.0);
        $gapMm = isset($params['gap_mm']) && is_numeric($params['gap_mm']) ? (float) $params['gap_mm'] : null;
        $quantity = max(1, (int) ($params['quantity'] ?? 100));
        $material = trim((string) ($params['material'] ?? 'NHUA')) ?: 'NHUA';
        $rawDimMode = (string) ($params['dimension_mode'] ?? 'cut_size');
        $dimensionMode = in_array($rawDimMode, ['cut_size', 'artwork_size', 'fit_box'], true)
            ? $rawDimMode
            : 'cut_size';
        $rawCutMode = (string) ($params['cut_mode'] ?? 'single_outer');
        $cutMode = in_array($rawCutMode, ['single_outer', 'split_objects'], true)
            ? $rawCutMode
            : 'single_outer';

        $preset = $this->resolvePreset(
            isset($params['sheet_preset_code']) ? (string) $params['sheet_preset_code'] : null,
        );

        if ($project === null) {
            $project = $this->projectService->createProject([
                'title'             => trim((string) ($params['title'] ?? '')) ?: 'Báo giá mẫu AI',
                'order_id'          => isset($params['order_id']) && is_numeric($params['order_id']) ? (int) $params['order_id'] : null,
                'sheet_preset_id'   => $preset?->id,
                'shape'             => ImpositionShape::Freeform->value,
                'width_mm'          => $widthMm,
                'height_mm'         => $heightMm ?? $widthMm,
                'offset_mm'         => $offsetMm,
                'bleed_mm'          => $bleedMm,
                'gap_x_mm'          => $gapMm ?? ($preset?->default_gap_mm ?? 2.0),
                'gap_y_mm'          => $gapMm ?? ($preset?->default_gap_mm ?? 2.0),
                'multi_item_policy' => (string) ($params['multi_item_policy'] ?? 'separate_sheets'),
                'is_saved'          => true,
            ], $userId);
        } else {
            $patch = [
                'width_mm'  => $widthMm,
                'offset_mm' => $offsetMm,
                'bleed_mm'  => $bleedMm,
            ];
            if ($heightMm !== null) {
                $patch['height_mm'] = $heightMm;
            }
            if ($gapMm !== null) {
                $patch['gap_x_mm'] = $gapMm;
                $patch['gap_y_mm'] = $gapMm;
            }
            if ($preset !== null && isset($params['sheet_preset_code'])) {
                $patch['sheet_preset_id'] = $preset->id;
            }
            $project->fill($patch)->save();
        }

        $existingItem = $project->items()->orderBy('sort_order')->first();
        $analyzeParams = [
            'label'              => trim((string) ($params['label'] ?? ($existingItem?->label ?? 'Mẫu 1'))),
            'quantity'           => $quantity,
            'bg_removal_mode'    => (string) ($params['bg_removal_mode'] ?? ($existingItem?->bg_removal_mode?->value ?? ImpositionBgMode::FloodFill->value)),
            'bg_tolerance'       => (int) ($params['bg_tolerance'] ?? ($existingItem?->bg_tolerance ?? 15)),
            'remove_inner_holes' => (bool) ($params['remove_inner_holes'] ?? ($existingItem?->remove_inner_holes ?? false)),
            'width_mm'           => $widthMm,
            'height_mm'          => $heightMm,
            'dimension_mode'     => $dimensionMode,
            'cut_mode'           => $cutMode,
            'offset_mm'          => $offsetMm,
            'bleed_mm'           => $bleedMm,
            'close_gap_mm'       => isset($params['close_gap_mm']) && is_numeric($params['close_gap_mm']) ? (float) $params['close_gap_mm'] : 0.0,
            'generate_proofs'    => true,
        ];
        if ($existingItem !== null) {
            $analyzeParams['item_id'] = (int) $existingItem->id;
        }
        if ($imagePath !== '') {
            $analyzeParams['local_image_path'] = $imagePath;
        }
        if (! empty($params['bg_seed_color'])) {
            $analyzeParams['bg_seed_color'] = (string) $params['bg_seed_color'];
        }

        $analyzedRes = $this->projectService->analyzeItem($project, $analyzeParams);
        $item = $analyzedRes['item'];
        $analyzed = $analyzedRes['analyzed'];
        $project = $analyzedRes['project'];

        // Đồng bộ hình dạng nhận diện thật từ ảnh lên phiên bình để chọn đúng solver (circle/ellipse/rectangle/freeform)
        $detectedShape = $analyzed->detectedShape;
        if (in_array($detectedShape, ['circle', 'rectangle', 'ellipse', 'freeform'], true)) {
            $project->update([
                'shape'     => $detectedShape,
                'width_mm'  => max($analyzed->cutWidthMm, $analyzed->artworkWidthMm),
                'height_mm' => max($analyzed->cutHeightMm, $analyzed->artworkHeightMm),
            ]);
        }

        $preview = $this->projectService->previewLayout($project->fresh(['sheetPreset', 'items']), [
            'material' => $material,
        ]);

        $layout = $preview['layout'];
        $pricing = $preview['pricing'];
        $plan = is_array($layout['plan'] ?? null) ? $layout['plan'] : [];
        $itemsPerSheet = (int) ($layout['items_per_sheet'] ?? 0);
        $totalSheets = (int) ($plan['total_sheets'] ?? 0);
        $previewBase = "/api/v1/admin/imposition/projects/{$project->id}/items/{$item->id}/preview";

        return [
            'ok'           => true,
            'project_id'   => (int) $project->id,
            'project_code' => (string) $project->code,
            'studio_url'   => $this->adminPaths->external("/admin/imposition?project_id={$project->id}"),
            'item_id'      => (int) $item->id,
            'item_analysis' => [
                'detected_shape'     => $analyzed->detectedShape,
                'artwork_width_mm'   => $analyzed->artworkWidthMm,
                'artwork_height_mm'  => $analyzed->artworkHeightMm,
                'cut_width_mm'       => $analyzed->cutWidthMm,
                'cut_height_mm'      => $analyzed->cutHeightMm,
                'offset_mm'          => $offsetMm,
                'effective_dpi'      => $analyzed->effectiveDpi,
                'dpi_status'         => $analyzed->dpiStatus,
                'dpi_warning'        => $analyzed->dpiWarning,
                'used_cached_mask'   => $analyzed->usedCachedMask,
                'validation'         => $analyzed->validation,
            ],
            'layout' => [
                'items_per_sheet'     => $itemsPerSheet,
                'selected_strategy'   => (string) ($layout['selected_strategy'] ?? ''),
                'utilization_percent' => (float) ($layout['utilization_percent'] ?? 0.0),
            ],
            'sheets_plan' => [
                'total_requested_items' => (int) ($plan['total_requested_items'] ?? $quantity),
                'total_sheets'          => $totalSheets,
                'total_actual_items'    => (int) ($plan['total_actual_items'] ?? ($itemsPerSheet * $totalSheets)),
                'total_surplus_items'   => (int) ($plan['total_surplus_items'] ?? 0),
                'breakdown'             => is_array($plan['breakdown'] ?? null) ? $plan['breakdown'] : [],
            ],
            'pricing' => [
                'found'                => (bool) ($pricing['found'] ?? false),
                'material'             => $material,
                'sku'                  => $pricing['sku'] ?? null,
                'unit_price_per_sheet' => (float) ($pricing['unit_price'] ?? 0.0),
                'total_amount'         => (float) ($pricing['subtotal'] ?? 0.0),
                'warnings'             => is_array($pricing['warnings'] ?? null) ? $pricing['warnings'] : [],
            ],
            'proof_images' => [
                'client_preview_url'  => $analyzed->clientPreviewPath ? "{$previewBase}?variant=client_preview" : null,
                'tech_proof_url'      => $analyzed->techProofPath ? "{$previewBase}?variant=tech_proof" : null,
                'client_preview_path' => $analyzed->clientPreviewPath,
                'tech_proof_path'     => $analyzed->techProofPath,
            ],
            'draft_order_hint' => [
                'imposition_project_id'   => (int) $project->id,
                'imposition_project_code' => (string) $project->code,
                'quantity_sheets'         => $totalSheets,
                'note_summary'            => sprintf(
                    'Phiên bình nháp %s (%s %s×%smm, %d con/tờ, %d tờ) — mở Studio để kiểm tra & xuất PDF/PLT khi in.',
                    $project->code,
                    $analyzed->detectedShape,
                    $analyzed->cutWidthMm,
                    $analyzed->cutHeightMm,
                    $itemsPerSheet,
                    $totalSheets,
                ),
            ],
        ];
    }

    private function resolvePreset(?string $code): ?ImpositionSheetPreset
    {
        if ($code !== null && trim($code) !== '') {
            $found = ImpositionSheetPreset::query()->active()->where('code', trim($code))->first();
            if ($found !== null) {
                return $found;
            }
        }

        return $this->presetService->resolveDefaultPreset();
    }
}
