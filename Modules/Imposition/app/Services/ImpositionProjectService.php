<?php

namespace Modules\Imposition\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Contracts\SheetPricingDirectoryContract;
use Modules\Imposition\DTOs\AnalyzedItemDto;
use Modules\Imposition\Enums\ImpositionBgMode;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Enums\ImpositionShape;
use Modules\Imposition\Models\ImpositionItem;
use Modules\Imposition\Models\ImpositionProject;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service quản lý phiên bình file (`imposition_projects`),
 * upload & phân tích từng mẫu tem (`imposition_items`), preview bố cục
 * trực quan và liên kết đơn hàng `order_id`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `ImpositionEngineClient`, `ImpositionPresetService` và Contract giá.
 * - createProject(): khởi tạo phiên bình mới kèm mã tự tăng `IMP-DDMMYY-XXX`.
 * - updateProject(): cập nhật thông số kích thước, khe bế, khổ giấy, chế độ bình.
 * - deleteProject(): xóa phiên bình và dọn thư mục upload/export liên quan.
 * - linkOrder(): gắn hoặc gỡ liên kết lỏng tới `order_id`.
 * - analyzeItem(): tải mới (hoặc phân tích lại) ảnh mẫu qua Python `/items/analyze`.
 * - updateItem() / deleteItem(): cập nhật nhãn/số lượng/thứ tự hoặc xóa mẫu.
 * - previewLayout(): gọi `/layout/calculate` (`include_placements=true`) + tạm tính giá DC-A3.
 * - resolveStoredFilePath(): xác minh & trả đường dẫn tuyệt đối an toàn bên trong `storage.root`.
 * - generateUniqueCode() / storeProjectUpload() / mergeItemMeta(): helper nội bộ.
 * =====================================================================
 */
class ImpositionProjectService
{
    /**
     * CHỨC NĂNG: Tiêm HTTP client Python Engine, preset service và tùy chọn contract bảng giá.
     * INPUT : ImpositionEngineClient, ImpositionPresetService, ?SheetPricingDirectoryContract.
     * OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionEngineClient $engineClient,
        private readonly ImpositionPresetService $presetService,
        private readonly ImpositionStorageService $storageService = new ImpositionStorageService(),
        private readonly ?SheetPricingDirectoryContract $sheetPricing = null,
    ) {}

    /**
     * CHỨC NĂNG: Tạo mới phiên bình file với phôi khổ giấy chỉ định hoặc mặc định của xưởng.
     * INPUT : array<string, mixed> $data, ?int $userId.
     * OUTPUT: ImpositionProject (eager load `sheetPreset`, `items`). SIDE EFFECT: ghi DB.
     * EXCEPTION: RuntimeException nếu hệ thống chưa có phôi khổ giấy nào.
     *
     * @param  array<string, mixed>  $data
     */
    public function createProject(array $data, ?int $userId = null): ImpositionProject
    {
        $presetId = isset($data['sheet_preset_id']) && is_numeric($data['sheet_preset_id']) ? (int) $data['sheet_preset_id'] : null;
        $preset = $this->presetService->resolveDefaultPreset($presetId);
        if ($preset === null) {
            throw new RuntimeException('Chưa có phôi khổ giấy hoạt động. Hãy tạo ít nhất 1 phôi trong Cài đặt.');
        }

        $defaultGap = (float) ($preset->default_gap_mm ?: config('imposition.defaults.gap_x_mm', 2.0));
        $widthMm = (float) ($data['width_mm'] ?? 50.0);
        $shape = (string) ($data['shape'] ?? ImpositionShape::Circle->value);
        $heightMm = $shape === ImpositionShape::Circle->value ? $widthMm : (float) ($data['height_mm'] ?? $widthMm);

        $project = ImpositionProject::query()->create([
            'code'              => $this->generateUniqueCode(),
            'title'             => trim((string) ($data['title'] ?? '')) ?: ('Phiên bình ' . now()->format('d/m H:i')),
            'order_id'          => isset($data['order_id']) && is_numeric($data['order_id']) ? (int) $data['order_id'] : null,
            'sheet_preset_id'   => $preset->id,
            'shape'             => $shape,
            'width_mm'          => $widthMm,
            'height_mm'         => $heightMm,
            'offset_mm'         => (float) ($data['offset_mm'] ?? config('imposition.defaults.offset_mm', 0.0)),
            'bleed_mm'          => (float) ($data['bleed_mm'] ?? config('imposition.defaults.bleed_mm', 1.5)),
            'gap_x_mm'          => (float) ($data['gap_x_mm'] ?? $defaultGap),
            'gap_y_mm'          => (float) ($data['gap_y_mm'] ?? $defaultGap),
            'layout_mode'       => (string) ($data['layout_mode'] ?? 'auto'),
            'multi_item_policy' => (string) ($data['multi_item_policy'] ?? config('imposition.defaults.multi_item_policy', 'separate_sheets')),
            'status'            => ImpositionProjectStatus::Draft->value,
            'created_by'        => $userId,
        ]);

        return $project->load(['sheetPreset', 'items']);
    }

    /**
     * CHỨC NĂNG: Cập nhật thông số hình học / khổ giấy / tiêu đề của phiên bình.
     * INPUT : ImpositionProject $project, array<string, mixed> $data.
     * OUTPUT: ImpositionProject (fresh kèm relations). SIDE EFFECT: cập nhật DB.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateProject(ImpositionProject $project, array $data): ImpositionProject
    {
        if (($data['shape'] ?? $project->shape->value) === ImpositionShape::Circle->value && isset($data['width_mm'])) {
            $data['height_mm'] = (float) $data['width_mm'];
        }

        $oldW = (float) $project->width_mm;
        $oldOff = (float) $project->offset_mm;
        $oldBleed = (float) $project->bleed_mm;

        $project->fill($data);
        $project->save();

        // Khi thay đổi Rộng, Offset bế hoặc Tràn lề trên phiên đã có ảnh mẫu -> tự phân tích lại đường bế ngay
        $needReanalyze = abs((float) $project->width_mm - $oldW) > 0.001
            || abs((float) $project->offset_mm - $oldOff) > 0.001
            || abs((float) $project->bleed_mm - $oldBleed) > 0.001;

        if ($needReanalyze) {
            $project->loadMissing('items');
            foreach ($project->items as $item) {
                $this->analyzeItem($project, [
                    'item_id'            => (int) $item->id,
                    'bg_removal_mode'    => $item->bg_removal_mode?->value ?? ImpositionBgMode::FloodFill->value,
                    'bg_tolerance'       => (int) $item->bg_tolerance,
                    'remove_inner_holes' => (bool) $item->remove_inner_holes,
                    'width_mm'           => (float) $project->width_mm,
                    'offset_mm'          => (float) $project->offset_mm,
                    'bleed_mm'           => (float) $project->bleed_mm,
                ]);
            }
        }

        return $project->fresh(['sheetPreset', 'items']);
    }

    /**
     * CHỨC NĂNG: Xóa phiên bình cùng các file tạm upload/export trên đĩa cục bộ.
     * INPUT : ImpositionProject $project. OUTPUT: void. SIDE EFFECT: xóa DB & file cục bộ.
     */
    public function deleteProject(ImpositionProject $project): void
    {
        $projectId = (int) $project->id;
        $code = (string) $project->code;

        DB::transaction(static function () use ($project): void {
            $project->delete();
        });

        $this->storageService->deleteProjectDirectories($projectId, $code);
    }

    /**
     * CHỨC NĂNG: Gắn hoặc gỡ liên kết lỏng (`order_id`) giữa phiên bình và Đơn hàng.
     * INPUT : ImpositionProject $project, ?int $orderId. OUTPUT: ImpositionProject. SIDE EFFECT: cập nhật DB.
     */
    public function linkOrder(ImpositionProject $project, ?int $orderId): ImpositionProject
    {
        $project->update([
            'order_id' => ($orderId !== null && $orderId > 0) ? $orderId : null,
        ]);

        return $project->fresh(['sheetPreset', 'items']);
    }

    /**
     * CHỨC NĂNG: Tải ảnh mới (hoặc phân tích lại mẫu có sẵn) qua Python `/items/analyze`,
     *            lưu thông số DPI/đường bế SVG vào `imposition_items` và cache Bezier vào `layout_result_json`.
     * INPUT : ImpositionProject $project, array<string, mixed> $params, ?UploadedFile $imageFile.
     * OUTPUT: array{item: ImpositionItem, analyzed: AnalyzedItemDto, project: ImpositionProject}.
     * SIDE EFFECT: ghi ảnh cục bộ, gọi HTTP Python `/items/analyze`, ghi DB.
     *
     * @param  array<string, mixed>  $params
     * @return array{item: ImpositionItem, analyzed: AnalyzedItemDto, project: ImpositionProject}
     */
    public function analyzeItem(ImpositionProject $project, array $params, ?UploadedFile $imageFile = null): array
    {
        $existingItem = isset($params['item_id']) && is_numeric($params['item_id'])
            ? $project->items()->find((int) $params['item_id'])
            : null;
        if (isset($params['item_id']) && $existingItem === null) {
            throw new InvalidArgumentException('Không tìm thấy mẫu tem thuộc phiên bình này.');
        }
        if ($existingItem === null && $imageFile === null) {
            throw new InvalidArgumentException('Cần tải lên tệp ảnh mẫu hoặc truyền `item_id` để phân tích lại.');
        }

        $sourceRelPath = $imageFile !== null
            ? $this->storageService->storeProjectUpload((int) $project->id, $imageFile)
            : (string) $existingItem->original_path;
        $bgMode = (string) ($params['bg_removal_mode'] ?? ($existingItem?->bg_removal_mode?->value ?? ImpositionBgMode::FloodFill->value));
        $bgTolerance = (int) ($params['bg_tolerance'] ?? ($existingItem?->bg_tolerance ?? 15));
        $removeInnerHoles = array_key_exists('remove_inner_holes', $params)
            ? (bool) $params['remove_inner_holes']
            : (bool) ($existingItem?->remove_inner_holes ?? false);

        $baseStem = pathinfo($sourceRelPath, PATHINFO_FILENAME);
        $dirRel = dirname($sourceRelPath);
        $stamp = now()->format('YmdHis') . '_' . Str::lower(Str::random(4));
        $bleedMm = (float) ($params['bleed_mm'] ?? $project->bleed_mm);

        $engineRes = $this->engineClient->analyzeItem([
            'source_path'           => $sourceRelPath,
            'output_processed_path' => "{$dirRel}/{$baseStem}_proc_{$stamp}.png",
            'output_bleed_path'     => $bleedMm > 0.01 ? "{$dirRel}/{$baseStem}_bleed_{$stamp}.png" : null,
            'bg_removal_mode'       => $bgMode,
            'bg_tolerance'          => max(0, min(80, $bgTolerance)),
            'remove_inner_holes'    => $removeInnerHoles,
            'width_mm'              => (float) ($params['width_mm'] ?? $project->width_mm),
            // Để null khi không truyền height_mm tường minh để Python giữ đúng tỷ lệ gốc ảnh (không kéo giãn đường bế)
            'height_mm'             => isset($params['height_mm']) && is_numeric($params['height_mm']) ? (float) $params['height_mm'] : null,
            'keep_aspect_ratio'     => true,
            'dimension_mode'        => (string) ($params['dimension_mode'] ?? 'artwork_size'),
            'offset_mm'             => (float) ($params['offset_mm'] ?? $project->offset_mm),
            'bleed_mm'              => $bleedMm,
        ]);

        $analyzed = AnalyzedItemDto::fromEngineResponse($engineRes);
        $item = DB::transaction(function () use ($project, $existingItem, $params, $sourceRelPath, $bgMode, $bgTolerance, $removeInnerHoles, $analyzed): ImpositionItem {
            $attrs = [
                'original_path'      => $sourceRelPath,
                'processed_path'     => $analyzed->processedPath,
                'bg_removal_mode'    => $bgMode,
                'bg_tolerance'       => $bgTolerance,
                'remove_inner_holes' => $removeInnerHoles,
                'trim_width_px'      => $analyzed->trimWidthPx,
                'trim_height_px'     => $analyzed->trimHeightPx,
                'effective_dpi'      => $analyzed->effectiveDpi,
                'contour_svg_path'   => $analyzed->contourSvgPath,
                'detected_shape'     => $analyzed->detectedShape,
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

            $this->mergeItemMeta($project, (int) $saved->id, $analyzed->toArray());
            $projectPatch = [];
            if ($project->status === ImpositionProjectStatus::Draft) {
                $projectPatch['status'] = ImpositionProjectStatus::Analyzed->value;
            }
            if ($project->shape !== ImpositionShape::Circle && $analyzed->artworkHeightMm > 0.5 && ! isset($params['height_mm'])) {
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
     * CHỨC NĂNG: Cập nhật nhanh nhãn, số lượng hoặc thứ tự hiển thị của 1 mẫu tem.
     * INPUT : ImpositionItem $item, array<string, mixed> $data. OUTPUT: ImpositionItem. SIDE EFFECT: cập nhật DB.
     *
     * @param  array<string, mixed>  $data
     */
    public function updateItem(ImpositionItem $item, array $data): ImpositionItem
    {
        $item->fill($data);
        $item->save();

        return $item->fresh();
    }

    /**
     * CHỨC NĂNG: Xóa 1 mẫu tem khỏi phiên bình và dọn metadata cache tương ứng.
     * INPUT : ImpositionProject $project, ImpositionItem $item. OUTPUT: void. SIDE EFFECT: xóa DB.
     */
    public function deleteItem(ImpositionProject $project, ImpositionItem $item): void
    {
        $itemId = (int) $item->id;
        $item->delete();

        $layoutJson = is_array($project->layout_result_json) ? $project->layout_result_json : [];
        if (isset($layoutJson['items_meta'][(string) $itemId])) {
            unset($layoutJson['items_meta'][(string) $itemId]);
            $project->update(['layout_result_json' => $layoutJson]);
        }
    }

    /**
     * CHỨC NĂNG: Gọi Python `/layout/calculate` (`include_placements=true`) cho toàn phiên bình,
     *            kèm tạm tính giá `DC-A3` qua `SheetPricingDirectoryContract` và lưu snapshot vào DB.
     * INPUT : ImpositionProject $project, array<string, mixed> $overrides.
     * OUTPUT: array{layout: array<string, mixed>, pricing: array<string, mixed>, project: ImpositionProject}.
     * SIDE EFFECT: gọi HTTP sang Engine, cập nhật `layout_result_json` & `status`.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{layout: array<string, mixed>, pricing: array<string, mixed>, project: ImpositionProject}
     */
    public function previewLayout(ImpositionProject $project, array $overrides = []): array
    {
        $project->loadMissing(['sheetPreset', 'items']);
        $preset = $project->sheetPreset;
        if ($preset === null) {
            throw new RuntimeException('Phiên bình chưa gắn phôi khổ giấy hợp lệ.');
        }

        $itemsPayload = $project->items->map(static fn (ImpositionItem $it): array => [
            'label'    => (string) $it->label,
            'quantity' => max(1, (int) $it->quantity),
        ])->values()->all();

        // Dùng đúng kích thước bao hợp nhất (artwork + đường bế thực tế) để khe bế 0 không bao giờ chồng đè hay dư khoảng trắng
        $packWidthMm = (float) ($overrides['width_mm'] ?? $project->width_mm);
        $packHeightMm = (float) ($overrides['height_mm'] ?? $project->height_mm);
        $dimensionMode = (string) ($overrides['dimension_mode'] ?? 'cut_size');
        $itemsMeta = (array) data_get($project->layout_result_json, 'items_meta', []);
        if ($itemsMeta !== [] && ! isset($overrides['width_mm']) && ! isset($overrides['height_mm'])) {
            $maxW = max(array_map(static fn ($m): float => max((float) ($m['cut_width_mm'] ?? 0.0), (float) ($m['artwork_width_mm'] ?? 0.0)), $itemsMeta));
            $maxH = max(array_map(static fn ($m): float => max((float) ($m['cut_height_mm'] ?? 0.0), (float) ($m['artwork_height_mm'] ?? 0.0)), $itemsMeta));
            if ($maxW > 0.5 && $maxH > 0.5) {
                $packWidthMm = $maxW;
                $packHeightMm = $maxH;
                $dimensionMode = 'cut_size';
            }
        }

        $enginePayload = [
            'sheet' => $preset->toEngineSheetSpec(),
            'item'  => [
                'shape'          => (string) ($overrides['shape'] ?? $project->shape->value),
                'width_mm'       => $packWidthMm,
                'height_mm'      => $packHeightMm,
                'offset_mm'      => (float) ($overrides['offset_mm'] ?? $project->offset_mm),
                'bleed_mm'       => (float) ($overrides['bleed_mm'] ?? $project->bleed_mm),
                'dimension_mode' => $dimensionMode,
            ],
            'gap_x_mm'           => (float) ($overrides['gap_x_mm'] ?? $project->gap_x_mm),
            'gap_y_mm'           => (float) ($overrides['gap_y_mm'] ?? $project->gap_y_mm),
            'layout_mode'        => (string) ($overrides['layout_mode'] ?? $project->layout_mode),
            'multi_item_policy'  => (string) ($overrides['multi_item_policy'] ?? $project->multi_item_policy),
            'include_placements' => true,
        ];

        if ($itemsPayload !== []) {
            $enginePayload['items'] = $itemsPayload;
        } elseif (isset($overrides['quantity']) && is_numeric($overrides['quantity'])) {
            $enginePayload['quantity'] = max(1, (int) $overrides['quantity']);
        }

        $layout = $this->engineClient->calculateLayout($enginePayload);
        $totalSheets = (int) data_get($layout, 'plan.total_sheets', 0);

        $material = trim((string) ($overrides['material'] ?? 'NHUA'));
        $pricingService = $this->sheetPricing
            ?? (app()->bound(SheetPricingDirectoryContract::class) ? app(SheetPricingDirectoryContract::class) : null);

        $pricing = ($pricingService !== null && $totalSheets > 0)
            ? $pricingService->resolveSheetPrice($material, $totalSheets, $preset->code)->toArray()
            : ['found' => false, 'total_sheets' => $totalSheets, 'unit_price' => 0.0, 'subtotal' => 0.0, 'warnings' => []];
        $existingJson = is_array($project->layout_result_json) ? $project->layout_result_json : [];
        $existingJson['last_layout'] = $layout;
        $existingJson['last_pricing'] = $pricing;
        $nextStatus = in_array($project->status, [ImpositionProjectStatus::Draft, ImpositionProjectStatus::Analyzed], true) ? ImpositionProjectStatus::LayoutReady->value : $project->status->value;
        $project->update(['layout_result_json' => $existingJson, 'status' => $nextStatus, 'last_error' => null]);

        return ['layout' => $layout, 'pricing' => $pricing, 'project' => $project->fresh(['sheetPreset', 'items'])];
    }

    /**
     * CHỨC NĂNG: Ủy quyền xác minh & trả đường dẫn thật trong path-jail cho `ImpositionStorageService`.
     * INPUT : string $relativePath. OUTPUT: string (đường dẫn thật). SIDE EFFECT: không.
     */
    public function resolveStoredFilePath(string $relativePath): string
    {
        return $this->storageService->resolveStoredFilePath($relativePath);
    }

    /**
     * CHỨC NĂNG: Sinh mã phiên bình duy nhất theo định dạng `IMP-DDMMYY-001`.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: chỉ đọc DB.
     */
    private function generateUniqueCode(): string
    {
        $prefix = 'IMP-' . now()->format('dmy') . '-';
        $countToday = ImpositionProject::query()->where('code', 'like', $prefix . '%')->count();
        $seq = $countToday + 1;

        while (ImpositionProject::query()->where('code', $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT))->exists()) {
            $seq++;
        }

        return $prefix . str_pad((string) $seq, 3, '0', STR_PAD_LEFT);
    }

    /**
     * CHỨC NĂNG: Lưu cache `AnalyzedItemDto` (gồm `bezier_paths`, `print_bleed_path`, `dpi_status`) vào `layout_result_json`.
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
