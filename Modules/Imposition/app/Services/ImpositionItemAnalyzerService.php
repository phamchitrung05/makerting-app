<?php

namespace Modules\Imposition\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Imposition\DTOs\AnalyzedItemDto;
use Modules\Imposition\Enums\ImpositionBgMode;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Enums\ImpositionShape;
use Modules\Imposition\Models\ImpositionItem;
use Modules\Imposition\Models\ImpositionProject;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service chuyên trách tách nền, lưu cache `mask_path`
 * và phân tích đường bế/Preflight cho từng mẫu tem (`imposition_items`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionEngineClient` và `ImpositionStorageService`.
 * - analyze(): điều phối tách nền mới hoặc tái sử dụng `mask_path` cache (< 15ms)
 *   khi chỉ thay đổi kích thước, offset, chế độ bế, đóng khe hoặc độ mượt Bezier.
 * - mergeItemMeta(): đồng bộ cache `AnalyzedItemDto` vào `project.layout_result_json`.
 * =====================================================================
 */
class ImpositionItemAnalyzerService
{
    public function __construct(
        private readonly ImpositionEngineClient $engineClient,
        private readonly ImpositionStorageService $storageService = new ImpositionStorageService(),
    ) {}

    /**
     * CHỨC NĂNG: Tải ảnh mới hoặc phân tích lại mẫu tem qua Python `/items/analyze`
     *            (tự động dùng lại `mask_path` khi thông số tách nền không đổi).
     * INPUT : ImpositionProject $project, array<string, mixed> $params, ?UploadedFile $imageFile, ?UploadedFile $maskFile.
     * OUTPUT: array{item: ImpositionItem, analyzed: AnalyzedItemDto, project: ImpositionProject}.
     * SIDE EFFECT: ghi ảnh cục bộ, gọi HTTP Python Engine, cập nhật DB.
     *
     * @param  array<string, mixed>  $params
     * @return array{item: ImpositionItem, analyzed: AnalyzedItemDto, project: ImpositionProject}
     */
    public function analyze(
        ImpositionProject $project,
        array $params,
        ?UploadedFile $imageFile = null,
        ?UploadedFile $maskFile = null,
    ): array {
        $existingItem = isset($params['item_id']) && is_numeric($params['item_id'])
            ? $project->items()->find((int) $params['item_id'])
            : null;
        if (isset($params['item_id']) && $existingItem === null) {
            throw new InvalidArgumentException('Không tìm thấy mẫu tem thuộc phiên bình này.');
        }
        $localImagePath = isset($params['local_image_path']) ? trim((string) $params['local_image_path']) : '';
        if ($existingItem === null && $imageFile === null && $localImagePath === '') {
            throw new InvalidArgumentException('Cần tải lên tệp ảnh mẫu hoặc truyền `item_id` để phân tích lại.');
        }

        if ($imageFile !== null) {
            $sourceRelPath = $this->storageService->storeProjectUpload((int) $project->id, $imageFile);
        } elseif ($localImagePath !== '') {
            $sourceRelPath = $this->storageService->importLocalImageToProject((int) $project->id, $localImagePath);
        } else {
            $sourceRelPath = (string) $existingItem->original_path;
        }
        $bgMode = (string) ($params['bg_removal_mode'] ?? ($existingItem?->bg_removal_mode?->value ?? ImpositionBgMode::None->value));
        $bgTolerance = (int) ($params['bg_tolerance'] ?? ($existingItem?->bg_tolerance ?? 15));
        $removeInnerHoles = array_key_exists('remove_inner_holes', $params)
            ? (bool) $params['remove_inner_holes']
            : (bool) ($existingItem?->remove_inner_holes ?? false);
        $borderMm = max(0.0, min(10.0, (float) ($params['border_mm'] ?? ($existingItem?->border_mm ?? 0.0))));
        $rawBorderColor = trim((string) ($params['border_color'] ?? ($existingItem?->border_color ?: '#FFFFFF')));
        $borderColor = preg_match('/^#[0-9A-Fa-f]{6}$/', $rawBorderColor) === 1 ? strtoupper($rawBorderColor) : '#FFFFFF';
        $rawBorderSizeMode = (string) ($params['border_size_mode'] ?? ($existingItem?->border_size_mode ?: 'keep_size'));
        $borderSizeMode = in_array($rawBorderSizeMode, ['keep_size', 'expand'], true) ? $rawBorderSizeMode : 'keep_size';
        $cutMode = (string) ($params['cut_mode'] ?? ($existingItem?->cut_mode ?: 'single_outer'));
        $cutShape = (string) ($params['cut_shape'] ?? ($project->shape?->value ?? 'auto'));
        $closeGapMm = (float) ($params['close_gap_mm'] ?? ($existingItem?->close_gap_mm ?? 0.0));
        $bezierErrorMm = (float) ($params['bezier_error_mm'] ?? ($existingItem?->bezier_error_mm ?? 0.18));

        $baseStem = pathinfo($sourceRelPath, PATHINFO_FILENAME);
        $dirRel = dirname($sourceRelPath);
        $stamp = now()->format('YmdHis') . '_' . Str::lower(Str::random(4));
        $bleedMm = (float) ($params['bleed_mm'] ?? $project->bleed_mm);

        // Quyết định dùng lại mask cache (< 15ms, không chạy lại tách nền) hay tách nền mới
        $customMaskRel = $maskFile !== null ? $this->storageService->storeProjectUpload((int) $project->id, $maskFile) : null;
        $hasExplicitSeed = ! empty($params['bg_seed_color']) || (is_array($params['bg_seed_point'] ?? null) && count($params['bg_seed_point']) === 2);
        $prevBorderMm = (float) ($existingItem?->border_mm ?? 0.0);
        $prevBorderColor = strtoupper((string) ($existingItem?->border_color ?: '#FFFFFF'));
        $prevBorderSizeMode = (string) ($existingItem?->border_size_mode ?: 'keep_size');
        $bgParamsChanged = $imageFile !== null
            || $localImagePath !== ''
            || $existingItem === null
            || $hasExplicitSeed
            || empty($existingItem->processed_path)
            || ($customMaskRel === null && empty($existingItem->mask_path))
            || $bgMode !== ($existingItem->bg_removal_mode?->value ?? ImpositionBgMode::None->value)
            || $bgTolerance !== (int) $existingItem->bg_tolerance
            || $removeInnerHoles !== (bool) $existingItem->remove_inner_holes
            || abs($borderMm - $prevBorderMm) > 0.001
            || ($borderMm > 0.01 && ($borderColor !== $prevBorderColor || $borderSizeMode !== $prevBorderSizeMode));

        // Mặc định TẮT sinh ảnh tràn lề (`generate_bleed=false`) & 2 PNG duyệt (`generate_proofs=false`) khi thao tác trên Studio
        // để giữ tốc độ cache mask < 80ms; ảnh tràn lề được sinh tự động đúng 1 lần lúc Xuất PDF (hoặc on-demand khi xem preview bleed).
        $generateBleed = array_key_exists('generate_bleed', $params) ? (bool) $params['generate_bleed'] : false;
        $generateProofs = array_key_exists('generate_proofs', $params) ? (bool) $params['generate_proofs'] : false;
        $maxWorkingDpi = isset($params['max_working_dpi']) && is_numeric($params['max_working_dpi'])
            ? (float) $params['max_working_dpi']
            : (float) config('imposition.engine.max_working_dpi', 450);

        $isReanalyzeExisting = $existingItem !== null && $imageFile === null && $localImagePath === '';
        $explicitHeightMm = isset($params['height_mm']) && is_numeric($params['height_mm'])
            ? (float) $params['height_mm']
            : null;
        if (
            $explicitHeightMm === null
            && empty($params['auto_height'])
            && (float) $project->height_mm > 1.0
            && (
                in_array($cutShape, [ImpositionShape::Rectangle->value, ImpositionShape::Ellipse->value], true)
                || ($isReanalyzeExisting && in_array($cutShape, [ImpositionShape::Freeform->value, 'auto'], true))
            )
        ) {
            $explicitHeightMm = (float) $project->height_mm;
        }

        $payload = [
            'source_path'                => $sourceRelPath,
            'output_processed_path'      => "{$dirRel}/{$baseStem}_proc_{$stamp}.png",
            'output_studio_preview_path' => "{$dirRel}/{$baseStem}_proc_{$stamp}_preview.webp",
            'output_mask_path'           => "{$dirRel}/{$baseStem}_mask_{$stamp}.png",
            'output_bleed_path'          => $bleedMm > 0.01 ? "{$dirRel}/{$baseStem}_bleed_{$stamp}.png" : null,
            'generate_bleed'             => $generateBleed,
            'max_working_dpi'            => max(0.0, $maxWorkingDpi),
            'output_client_preview_path' => $generateProofs ? "{$dirRel}/{$baseStem}_client_{$stamp}.png" : null,
            'output_tech_proof_path'     => $generateProofs ? "{$dirRel}/{$baseStem}_tech_{$stamp}.png" : null,
            'generate_proofs'            => $generateProofs,
            'bg_removal_mode'       => $bgMode,
            'bg_tolerance'          => max(0, min(80, $bgTolerance)),
            'remove_inner_holes'    => $removeInnerHoles,
            'width_mm'              => (float) ($params['width_mm'] ?? $project->width_mm),
            'height_mm'             => $explicitHeightMm,
            'keep_aspect_ratio'     => true,
            'dimension_mode'        => (string) ($params['dimension_mode'] ?? 'artwork_size'),
            'cut_shape'             => $cutShape,
            'cut_mode'              => $cutMode,
            'offset_mm'             => (float) ($params['offset_mm'] ?? $project->offset_mm),
            'bleed_mm'              => $bleedMm,
            'border_mm'             => $borderMm,
            'border_color'          => $borderColor,
            'border_size_mode'      => $borderSizeMode,
            'close_gap_mm'          => max(0.0, min(10.0, $closeGapMm)),
            'bezier_error_mm'       => max(0.03, min(2.0, $bezierErrorMm)),
        ];
        if (! $bgParamsChanged && $existingItem !== null) {
            $payload['cached_processed_path'] = (string) $existingItem->processed_path;
            $payload['cached_mask_path'] = $customMaskRel ?? (string) $existingItem->mask_path;
        }
        if (! empty($params['bg_seed_color'])) {
            $payload['bg_seed_color'] = (string) $params['bg_seed_color'];
        }
        if (is_array($params['bg_seed_point'] ?? null) && count($params['bg_seed_point']) === 2) {
            $payload['bg_seed_point'] = [(float) $params['bg_seed_point'][0], (float) $params['bg_seed_point'][1]];
        }
        if (isset($params['min_island_area_mm2']) && is_numeric($params['min_island_area_mm2'])) {
            $payload['min_island_area_mm2'] = (float) $params['min_island_area_mm2'];
        }
        if (isset($params['min_neck_mm']) && is_numeric($params['min_neck_mm'])) {
            $payload['min_neck_mm'] = (float) $params['min_neck_mm'];
        }

        $analyzed = AnalyzedItemDto::fromEngineResponse($this->engineClient->analyzeItem($payload));
        $item = DB::transaction(function () use ($project, $existingItem, $params, $sourceRelPath, $bgMode, $bgTolerance, $removeInnerHoles, $borderMm, $borderColor, $borderSizeMode, $cutMode, $closeGapMm, $bezierErrorMm, $explicitHeightMm, $analyzed): ImpositionItem {
            $attrs = [
                'original_path'           => $sourceRelPath,
                'processed_path'          => $analyzed->processedPath,
                'mask_path'               => $analyzed->maskPath ?? $existingItem?->mask_path,
                'bg_removal_mode'         => $bgMode,
                'bg_tolerance'            => $bgTolerance,
                'remove_inner_holes'      => $removeInnerHoles,
                'border_mm'               => $borderMm,
                'border_color'            => $borderColor,
                'border_size_mode'        => $borderSizeMode,
                'cut_mode'                => $cutMode,
                'close_gap_mm'            => $closeGapMm,
                'bezier_error_mm'         => $bezierErrorMm,
                'trim_width_px'           => $analyzed->trimWidthPx,
                'trim_height_px'          => $analyzed->trimHeightPx,
                'effective_dpi'           => $analyzed->effectiveDpi,
                'contour_svg_path'        => $analyzed->contourSvgPath,
                'detected_shape'          => $analyzed->detectedShape,
                'cutline_validation_json' => $analyzed->validation !== [] ? $analyzed->validation : null,
            ];

            if ($existingItem !== null) {
                if (isset($params['label']) && trim((string) $params['label']) !== '') {
                    $attrs['label'] = trim((string) $params['label']);
                }
                if (isset($params['quantity']) && is_numeric($params['quantity'])) {
                    $attrs['quantity'] = max(1, (int) $params['quantity']);
                }
                $existingItem->update($attrs);
                $saved = $existingItem->fresh();
            } else {
                $nextOrder = ((int) $project->items()->max('sort_order')) + 1;
                $saved = $project->items()->create(array_merge($attrs, [
                    'sort_order' => $nextOrder,
                    'label'      => trim((string) ($params['label'] ?? '')) ?: ('Mẫu ' . $nextOrder),
                    'quantity'   => max(1, (int) ($params['quantity'] ?? 100)),
                ]));
            }

            $metaPayload = $analyzed->toArray();
            if (empty($metaPayload['studio_preview_path']) && $existingItem !== null && $analyzed->usedCachedMask) {
                $prevStudioPreview = data_get($project->layout_result_json, "items_meta.{$existingItem->id}.studio_preview_path");
                if (is_string($prevStudioPreview) && $prevStudioPreview !== '') {
                    $metaPayload['studio_preview_path'] = $prevStudioPreview;
                }
            }
            $this->mergeItemMeta($project, (int) $saved->id, $metaPayload);
            $projectPatch = [];
            if ($project->status === ImpositionProjectStatus::Draft) {
                $projectPatch['status'] = ImpositionProjectStatus::Analyzed->value;
            }
            if ($project->shape !== ImpositionShape::Circle && $analyzed->artworkHeightMm > 0.5 && $explicitHeightMm === null) {
                $projectPatch['height_mm'] = round($analyzed->artworkHeightMm, 2);
            }
            if ($projectPatch !== []) {
                $project->update($projectPatch);
            }

            return $saved;
        });

        return [
            'item'     => $item,
            'analyzed' => $analyzed,
            'project'  => $project->fresh(['sheetPreset', 'items']),
        ];
    }

    /**
     * CHỨC NĂNG: Lưu cache `AnalyzedItemDto` vào `layout_result_json.items_meta`.
     * INPUT : ImpositionProject $project, int $itemId, array<string, mixed> $meta. OUTPUT: void. SIDE EFFECT: cập nhật DB.
     *
     * @param  array<string, mixed>  $meta
     */
    private function mergeItemMeta(ImpositionProject $project, int $itemId, array $meta): void
    {
        $json = is_array($project->layout_result_json) ? $project->layout_result_json : [];
        $itemsMeta = is_array($json['items_meta'] ?? null) ? $json['items_meta'] : [];
        $itemsMeta[(string) $itemId] = $meta;
        $json['items_meta'] = $itemsMeta;
        $project->update(['layout_result_json' => $json]);
    }
}
