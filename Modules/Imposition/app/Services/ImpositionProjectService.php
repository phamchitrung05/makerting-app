<?php

namespace Modules\Imposition\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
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
        private readonly ?ImpositionItemAnalyzerService $itemAnalyzer = null,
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

        $defaultGapX = (float) config('imposition.defaults.gap_x_mm', 0.0);
        $defaultGapY = (float) config('imposition.defaults.gap_y_mm', 0.0);
        $widthMm = (float) ($data['width_mm'] ?? 50.0);
        $shape = (string) ($data['shape'] ?? ImpositionShape::Circle->value);
        $heightMm = $shape === ImpositionShape::Circle->value ? $widthMm : (float) ($data['height_mm'] ?? $widthMm);

        $orderId = isset($data['order_id']) && is_numeric($data['order_id']) ? (int) $data['order_id'] : null;
        $isSaved = (bool) ($data['is_saved'] ?? false) || ($orderId !== null && $orderId > 0);

        $project = ImpositionProject::query()->create([
            'code'              => $this->generateUniqueCode(),
            'title'             => trim((string) ($data['title'] ?? '')) ?: ('Phiên bình ' . now()->format('d/m H:i')),
            'order_id'          => $orderId,
            'sheet_preset_id'   => $preset->id,
            'shape'             => $shape,
            'width_mm'          => $widthMm,
            'height_mm'         => $heightMm,
            'offset_mm'         => (float) ($data['offset_mm'] ?? config('imposition.defaults.offset_mm', -0.5)),
            'bleed_mm'          => (float) ($data['bleed_mm'] ?? config('imposition.defaults.bleed_mm', 0.0)),
            'gap_x_mm'          => (float) ($data['gap_x_mm'] ?? $defaultGapX),
            'gap_y_mm'          => (float) ($data['gap_y_mm'] ?? $defaultGapY),
            'layout_mode'        => (string) ($data['layout_mode'] ?? 'auto'),
            'multi_item_policy'  => (string) ($data['multi_item_policy'] ?? config('imposition.defaults.multi_item_policy', 'separate_sheets')),
            'cutline_style'      => in_array((string) ($data['cutline_style'] ?? 'per_item'), ['per_item', 'shared_grid'], true)
                ? (string) ($data['cutline_style'] ?? 'per_item')
                : 'per_item',
            'cutline_overcut_mm' => max(0.0, min(5.0, (float) ($data['cutline_overcut_mm'] ?? 0.0))),
            'status'             => ImpositionProjectStatus::Draft->value,
            'is_saved'          => $isSaved,
            'saved_at'          => $isSaved ? now() : null,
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

        $oldShape = (string) ($project->shape?->value ?? '');
        $oldW = (float) $project->width_mm;
        $oldH = (float) $project->height_mm;
        $oldOff = (float) $project->offset_mm;
        $oldBleed = (float) $project->bleed_mm;

        if (array_key_exists('is_saved', $data) && (bool) $data['is_saved'] && ! $project->is_saved) {
            $data['saved_at'] = now();
        }

        $project->fill($data);
        $project->save();

        $newShape = (string) ($project->shape?->value ?? 'freeform');
        $shapeChanged = $newShape !== $oldShape;
        $heightChanged = abs((float) $project->height_mm - $oldH) > 0.001;
        $usesExplicitHeight = $newShape !== ImpositionShape::Circle->value;
        // Khi đổi từ Tròn -> Bế theo viền mà người dùng chưa nhập lại Cao, để Python tự tính chiều cao theo tỷ lệ ảnh thật
        $autoHeightOnCircleToFreeform = $shapeChanged
            && $oldShape === ImpositionShape::Circle->value
            && $newShape === ImpositionShape::Freeform->value
            && ! $heightChanged;

        // Khi thay đổi Hình dạng, Rộng/Cao, Offset bế hoặc Tràn lề trên phiên đã có ảnh mẫu -> tự tính lại đường bế tức thì (Cache Mask)
        $needReanalyze = $shapeChanged
            || abs((float) $project->width_mm - $oldW) > 0.001
            || ($heightChanged && $usesExplicitHeight)
            || abs((float) $project->offset_mm - $oldOff) > 0.001
            || abs((float) $project->bleed_mm - $oldBleed) > 0.001;

        if ($needReanalyze) {
            $project->loadMissing('items');
            $itemsMeta = (array) data_get($project->layout_result_json, 'items_meta', []);
            foreach ($project->items as $item) {
                $itemMeta = is_array($itemsMeta[(string) $item->id] ?? null) ? $itemsMeta[(string) $item->id] : [];
                $dimMode = (string) ($itemMeta['dimension_mode'] ?? 'artwork_size');
                $reanalyzeParams = [
                    'item_id'            => (int) $item->id,
                    'bg_removal_mode'    => $item->bg_removal_mode?->value ?? ImpositionBgMode::None->value,
                    'bg_tolerance'       => (int) $item->bg_tolerance,
                    'remove_inner_holes' => (bool) $item->remove_inner_holes,
                    'border_mm'          => (float) ($item->border_mm ?? 0.0),
                    'border_color'       => strtoupper((string) ($item->border_color ?: '#FFFFFF')),
                    'border_size_mode'   => (string) ($item->border_size_mode ?: 'keep_size'),
                    'dimension_mode'     => $dimMode,
                    'cut_shape'          => $newShape,
                    'cut_mode'           => (string) ($item->cut_mode ?: 'single_outer'),
                    'close_gap_mm'       => (float) ($item->close_gap_mm ?? 0.0),
                    'bezier_error_mm'    => (float) ($item->bezier_error_mm ?? 0.18),
                    'width_mm'           => (float) $project->width_mm,
                    'offset_mm'          => (float) $project->offset_mm,
                    'bleed_mm'           => (float) $project->bleed_mm,
                ];
                if ($autoHeightOnCircleToFreeform) {
                    $reanalyzeParams['auto_height'] = true;
                } elseif ($dimMode === 'fit_box' || $usesExplicitHeight) {
                    $reanalyzeParams['height_mm'] = (float) $project->height_mm;
                }
                $this->analyzeItem($project, $reanalyzeParams);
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
     * CHỨC NĂNG: Lưu chính thức bài bình vào danh sách đã lưu (đánh dấu `is_saved = true`, `saved_at = now()`).
     * INPUT : ImpositionProject $project, ?string $title. OUTPUT: ImpositionProject. SIDE EFFECT: cập nhật DB.
     */
    public function saveProject(ImpositionProject $project, ?string $title = null): ImpositionProject
    {
        $patch = [
            'is_saved' => true,
            'saved_at' => now(),
        ];
        if ($title !== null && trim($title) !== '') {
            $patch['title'] = trim($title);
        }

        $project->update($patch);

        return $project->fresh(['sheetPreset', 'items']);
    }

    /**
     * CHỨC NĂNG: Gắn hoặc gỡ liên kết lỏng (`order_id`) giữa phiên bình và Đơn hàng.
     * INPUT : ImpositionProject $project, ?int $orderId. OUTPUT: ImpositionProject. SIDE EFFECT: cập nhật DB.
     */
    public function linkOrder(ImpositionProject $project, ?int $orderId): ImpositionProject
    {
        $validOrderId = ($orderId !== null && $orderId > 0) ? $orderId : null;
        $patch = ['order_id' => $validOrderId];
        if ($validOrderId !== null) {
            $patch['is_saved'] = true;
            $patch['saved_at'] = $project->saved_at ?? now();
        }

        $project->update($patch);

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
    public function analyzeItem(
        ImpositionProject $project,
        array $params,
        ?UploadedFile $imageFile = null,
        ?UploadedFile $maskFile = null,
    ): array {
        $analyzer = $this->itemAnalyzer ?? new ImpositionItemAnalyzerService($this->engineClient, $this->storageService);

        return $analyzer->analyze($project, $params, $imageFile, $maskFile);
    }

    /**
     * CHỨC NĂNG: Sinh on-demand 2 ảnh PNG duyệt (`client_preview` + `tech_proof`) dùng `cached_mask_path`
     *            chỉ khi nhân viên thực sự bấm tải PNG duyệt (không làm chậm thao tác chỉnh thông số Studio).
     * INPUT : ImpositionProject $project, ImpositionItem $item.
     * OUTPUT: array<string, mixed> (metadata mới của item chứa `client_preview_path` & `tech_proof_path`).
     * SIDE EFFECT: gọi Python Engine sinh 2 PNG duyệt và cập nhật `items_meta`.
     *
     * @return array<string, mixed>
     */
    public function ensureItemProofs(ImpositionProject $project, ImpositionItem $item): array
    {
        $itemsMeta = (array) data_get($project->layout_result_json, 'items_meta', []);
        $itemMeta = is_array($itemsMeta[(string) $item->id] ?? null) ? $itemsMeta[(string) $item->id] : [];
        $dimMode = (string) ($itemMeta['dimension_mode'] ?? 'artwork_size');
        $shape = (string) ($project->shape?->value ?? 'freeform');

        $params = [
            'item_id'            => (int) $item->id,
            'bg_removal_mode'    => $item->bg_removal_mode?->value ?? ImpositionBgMode::None->value,
            'bg_tolerance'       => (int) $item->bg_tolerance,
            'remove_inner_holes' => (bool) $item->remove_inner_holes,
            'border_mm'          => (float) ($item->border_mm ?? 0.0),
            'border_color'       => strtoupper((string) ($item->border_color ?: '#FFFFFF')),
            'border_size_mode'   => (string) ($item->border_size_mode ?: 'keep_size'),
            'dimension_mode'     => $dimMode,
            'cut_shape'          => $shape,
            'cut_mode'           => (string) ($item->cut_mode ?: 'single_outer'),
            'close_gap_mm'       => (float) ($item->close_gap_mm ?? 0.0),
            'bezier_error_mm'    => (float) ($item->bezier_error_mm ?? 0.18),
            'width_mm'           => (float) $project->width_mm,
            'offset_mm'          => (float) $project->offset_mm,
            'bleed_mm'           => (float) $project->bleed_mm,
            'generate_proofs'    => true,
        ];
        if ($dimMode === 'fit_box' || $shape !== ImpositionShape::Circle->value) {
            $params['height_mm'] = (float) $project->height_mm;
        }

        $res = $this->analyzeItem($project, $params);

        return $res['analyzed']->toArray();
    }

    /**
     * CHỨC NĂNG: Sinh on-demand ảnh tràn lề `print_bleed_path` khi người dùng chủ động mở xem `?variant=bleed`.
     * INPUT : ImpositionProject $project, ImpositionItem $item.
     * OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function ensureItemBleed(ImpositionProject $project, ImpositionItem $item): array
    {
        $itemsMeta = (array) data_get($project->layout_result_json, 'items_meta', []);
        $itemMeta = is_array($itemsMeta[(string) $item->id] ?? null) ? $itemsMeta[(string) $item->id] : [];
        $dimMode = (string) ($itemMeta['dimension_mode'] ?? 'artwork_size');
        $shape = (string) ($project->shape?->value ?? 'freeform');

        $params = [
            'item_id'            => (int) $item->id,
            'bg_removal_mode'    => $item->bg_removal_mode?->value ?? ImpositionBgMode::None->value,
            'bg_tolerance'       => (int) $item->bg_tolerance,
            'remove_inner_holes' => (bool) $item->remove_inner_holes,
            'border_mm'          => (float) ($item->border_mm ?? 0.0),
            'border_color'       => strtoupper((string) ($item->border_color ?: '#FFFFFF')),
            'border_size_mode'   => (string) ($item->border_size_mode ?: 'keep_size'),
            'dimension_mode'     => $dimMode,
            'cut_shape'          => $shape,
            'cut_mode'           => (string) ($item->cut_mode ?: 'single_outer'),
            'close_gap_mm'       => (float) ($item->close_gap_mm ?? 0.0),
            'bezier_error_mm'    => (float) ($item->bezier_error_mm ?? 0.18),
            'width_mm'           => (float) $project->width_mm,
            'offset_mm'          => (float) $project->offset_mm,
            'bleed_mm'           => (float) $project->bleed_mm,
            'generate_bleed'     => true,
        ];
        if ($dimMode === 'fit_box' || $shape !== ImpositionShape::Circle->value) {
            $params['height_mm'] = (float) $project->height_mm;
        }

        $res = $this->analyzeItem($project, $params);

        return $res['analyzed']->toArray();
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

        $effectiveShape = (string) ($overrides['shape'] ?? $project->shape->value);
        $contourPoly = null;
        if ($effectiveShape === ImpositionShape::Freeform->value && $itemsMeta !== []) {
            foreach ($itemsMeta as $meta) {
                if (is_array($meta['contour_polygon_mm'] ?? null) && count($meta['contour_polygon_mm']) >= 3) {
                    $contourPoly = $meta['contour_polygon_mm'];
                    break;
                }
            }
        }

        $itemSpec = [
            'shape'          => $effectiveShape,
            'width_mm'       => $packWidthMm,
            'height_mm'      => $packHeightMm,
            'offset_mm'      => (float) ($overrides['offset_mm'] ?? $project->offset_mm),
            'bleed_mm'       => (float) ($overrides['bleed_mm'] ?? $project->bleed_mm),
            'dimension_mode' => $dimensionMode,
        ];
        if ($contourPoly !== null) {
            $itemSpec['contour_polygon_mm'] = $contourPoly;
        }

        $enginePayload = [
            'sheet'              => $preset->toEngineSheetSpec(),
            'item'               => $itemSpec,
            'gap_x_mm'           => (float) ($overrides['gap_x_mm'] ?? $project->gap_x_mm),
            'gap_y_mm'           => (float) ($overrides['gap_y_mm'] ?? $project->gap_y_mm),
            'layout_mode'        => (string) ($overrides['layout_mode'] ?? $project->layout_mode),
            'multi_item_policy'  => (string) ($overrides['multi_item_policy'] ?? $project->multi_item_policy),
            'cutline_style'      => (string) ($overrides['cutline_style'] ?? ($project->cutline_style ?: 'per_item')),
            'cutline_overcut_mm' => (float) ($overrides['cutline_overcut_mm'] ?? ($project->cutline_overcut_mm ?? 0.0)),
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
        $existingJson['layout_signature'] = $this->computeLayoutSignature($project);
        $nextStatus = in_array($project->status, [ImpositionProjectStatus::Draft, ImpositionProjectStatus::Analyzed], true) ? ImpositionProjectStatus::LayoutReady->value : $project->status->value;
        $project->update(['layout_result_json' => $existingJson, 'status' => $nextStatus, 'last_error' => null]);

        return ['layout' => $layout, 'pricing' => $pricing, 'project' => $project->fresh(['sheetPreset', 'items'])];
    }

    /**
     * CHỨC NĂNG: Tính chữ ký hình học của phiên bình để Job Xuất PDF tái sử dụng ngay `last_layout`
     *            nếu thông số khổ giấy, kích thước, khe bế và số lượng mẫu không hề thay đổi.
     */
    public function computeLayoutSignature(ImpositionProject $project): string
    {
        $project->loadMissing(['sheetPreset', 'items']);
        $itemsMeta = (array) data_get($project->layout_result_json, 'items_meta', []);

        $itemSig = $project->items->map(static function (ImpositionItem $it) use ($itemsMeta): array {
            $meta = is_array($itemsMeta[(string) $it->id] ?? null) ? $itemsMeta[(string) $it->id] : [];

            return [
                'id'   => (int) $it->id,
                'qty'  => (int) $it->quantity,
                'cw'   => round((float) ($meta['cut_width_mm'] ?? 0.0), 3),
                'ch'   => round((float) ($meta['cut_height_mm'] ?? 0.0), 3),
                'aw'   => round((float) ($meta['artwork_width_mm'] ?? 0.0), 3),
                'ah'   => round((float) ($meta['artwork_height_mm'] ?? 0.0), 3),
                'poly' => isset($meta['contour_polygon_mm']) ? count((array) $meta['contour_polygon_mm']) : 0,
            ];
        })->values()->all();

        return md5((string) json_encode([
            'preset_id'  => (int) $project->sheet_preset_id,
            'preset_ver' => (string) ($project->sheetPreset?->updated_at?->toIso8601String() ?? ''),
            'shape'      => (string) ($project->shape?->value ?? $project->shape),
            'w'          => round((float) $project->width_mm, 3),
            'h'          => round((float) $project->height_mm, 3),
            'off'        => round((float) $project->offset_mm, 3),
            'gx'         => round((float) $project->gap_x_mm, 3),
            'gy'         => round((float) $project->gap_y_mm, 3),
            'mode'          => (string) $project->layout_mode,
            'policy'        => (string) $project->multi_item_policy,
            'cutline_style' => (string) ($project->cutline_style ?: 'per_item'),
            'overcut_mm'    => round((float) ($project->cutline_overcut_mm ?? 0.0), 3),
            'items'         => $itemSig,
        ]));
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
}
