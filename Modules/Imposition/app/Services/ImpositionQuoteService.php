<?php

namespace Modules\Imposition\Services;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Core\Contracts\SheetPricingDirectoryContract;
use Modules\Core\DTOs\SheetPriceQuoteDto;
use Modules\Imposition\DTOs\ImpositionLayoutDto;
use Modules\Imposition\DTOs\ImpositionQuoteDto;
use Modules\Imposition\Models\ImpositionSheetPreset;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tính bình bài & báo giá tem tính theo tờ
 * (`ImpositionQuoteService.php`).
 * =====================================================================
 *
 * Kết hợp 2 nguồn chân lý qua DTO bất biến:
 * 1. `ImpositionEngineClient::calculateLayout()` -> `ImpositionLayoutDto`.
 * 2. `SheetPricingDirectoryContract::resolveSheetPrice()` -> `SheetPriceQuoteDto`.
 * Trả về `ImpositionQuoteDto` dùng chung cho Agent Hoa & REST API.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - calculateAndQuote(): tính số con/tờ, tổng tờ tách theo mẫu và báo giá DC-A3.
 * - resolvePreset(): tìm phôi khổ giấy theo ID, mã hoặc mặc định của xưởng.
 * - normalizeShape(): chuẩn hóa hình dạng tiếng Việt/Anh về enum chuẩn.
 * - normalizeItems(): chuẩn hóa mảng nhiều nội dung cùng kích thước khác số lượng.
 * - strategyLabel(): dịch mã chiến lược bình sang nhãn tiếng Việt dễ đọc.
 * - buildDraftNoteSummary(): tạo ghi chú tóm tắt quy cách cho đơn nháp.
 * =====================================================================
 */
class ImpositionQuoteService
{
    /**
     * CHỨC NĂNG: Tiêm HTTP client Python Engine, service quản lý preset và contract bảng giá.
     * INPUT : ImpositionEngineClient, ImpositionPresetService, ?SheetPricingDirectoryContract.
     * OUTPUT: void. SIDE EFFECT: không.
     */
    public function __construct(
        private readonly ImpositionEngineClient $engineClient,
        private readonly ImpositionPresetService $presetService,
        private readonly ?SheetPricingDirectoryContract $sheetPricing = null,
    ) {}

    /**
     * CHỨC NĂNG: Tính số con/tờ, bảng tách tờ từng mẫu (`separate_sheets`) và tạm tính giá `DC-A3`.
     * INPUT : array<string, mixed> $params (shape, width_mm, height_mm, material, quantity|items...).
     * OUTPUT: ImpositionQuoteDto.
     * SIDE EFFECT: gọi HTTP nội bộ sang Python `/layout/calculate` và đọc bảng giá `Product`.
     * EXCEPTION: InvalidArgumentException nếu kích thước <= 0; ImpositionEngineException nếu Engine lỗi.
     *
     * @param  array<string, mixed>  $params
     */
    public function calculateAndQuote(array $params): ImpositionQuoteDto
    {
        $shape = $this->normalizeShape((string) ($params['shape'] ?? 'rectangle'));
        $widthMm = (float) ($params['width_mm'] ?? 0);
        $heightMm = isset($params['height_mm']) && is_numeric($params['height_mm']) && (float) $params['height_mm'] > 0
            ? (float) $params['height_mm']
            : $widthMm;

        if ($widthMm <= 0 || $heightMm <= 0) {
            throw new InvalidArgumentException('Kích thước tem (`width_mm`, `height_mm`) phải lớn hơn 0 mm.');
        }

        if ($shape === 'circle') {
            $heightMm = $widthMm;
        }

        $preset = $this->resolvePreset(
            presetId: isset($params['sheet_preset_id']) && is_numeric($params['sheet_preset_id']) ? (int) $params['sheet_preset_id'] : null,
            presetCode: isset($params['sheet_preset_code']) ? (string) $params['sheet_preset_code'] : null,
        );

        $sheetSpec = $preset !== null
            ? $preset->toEngineSheetSpec()
            : [
                'width_mm'         => 330.0,
                'height_mm'        => 420.0,
                'margin_top_mm'    => 2.5,
                'margin_right_mm'  => 2.5,
                'margin_bottom_mm' => 2.5,
                'margin_left_mm'   => 2.5,
                'safe_box_mm'      => ['x' => 2.5, 'y' => 2.5, 'width' => 325.0, 'height' => 415.0],
                'keepout_rects_mm' => [
                    ['x' => 2.5, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 318.0, 'y' => 6.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 2.5, 'y' => 408.0, 'width' => 9.5, 'height' => 6.0],
                    ['x' => 318.0, 'y' => 408.0, 'width' => 9.5, 'height' => 6.0],
                ],
            ];

        $defaultGap = $preset !== null ? (float) $preset->default_gap_mm : (float) config('imposition.defaults.gap_x_mm', 2.0);
        $gapX = isset($params['gap_x_mm']) && is_numeric($params['gap_x_mm'])
            ? (float) $params['gap_x_mm']
            : (isset($params['gap_mm']) && is_numeric($params['gap_mm']) ? (float) $params['gap_mm'] : $defaultGap);
        $gapY = isset($params['gap_y_mm']) && is_numeric($params['gap_y_mm'])
            ? (float) $params['gap_y_mm']
            : (isset($params['gap_mm']) && is_numeric($params['gap_mm']) ? (float) $params['gap_mm'] : $defaultGap);

        $multiItemPolicy = strtolower(trim((string) ($params['multi_item_policy'] ?? config('imposition.defaults.multi_item_policy', 'separate_sheets'))));
        if (! in_array($multiItemPolicy, ['separate_sheets', 'combined_sheets'], true)) {
            $multiItemPolicy = 'separate_sheets';
        }

        $dimensionMode = (string) ($params['dimension_mode'] ?? 'cut_size');
        if (! in_array($dimensionMode, ['cut_size', 'artwork_size', 'fit_box'], true)) {
            $dimensionMode = 'cut_size';
        }

        $items = $this->normalizeItems($params['items'] ?? null);
        $quantity = isset($params['quantity']) && is_numeric($params['quantity']) && (int) $params['quantity'] > 0
            ? (int) $params['quantity']
            : null;

        $enginePayload = [
            'sheet'              => $sheetSpec,
            'item'               => [
                'shape'          => $shape,
                'width_mm'       => $widthMm,
                'height_mm'      => $heightMm,
                'offset_mm'      => isset($params['offset_mm']) && is_numeric($params['offset_mm']) ? (float) $params['offset_mm'] : 0.0,
                'bleed_mm'       => isset($params['bleed_mm']) && is_numeric($params['bleed_mm']) ? (float) $params['bleed_mm'] : 0.0,
                'dimension_mode' => $dimensionMode,
            ],
            'gap_x_mm'           => max(0.0, $gapX),
            'gap_y_mm'           => max(0.0, $gapY),
            'layout_mode'        => (string) ($params['layout_mode'] ?? 'auto'),
            'multi_item_policy'  => $multiItemPolicy,
            'include_placements' => (bool) ($params['include_placements'] ?? false),
        ];

        if ($items !== []) {
            $enginePayload['items'] = $items;
        } elseif ($quantity !== null) {
            $enginePayload['quantity'] = $quantity;
        }

        $layoutDto = ImpositionLayoutDto::fromEngineResponse(
            $this->engineClient->calculateLayout($enginePayload),
            $widthMm,
            $heightMm,
        );

        $plan = $layoutDto->plan;
        $totalSheets = (int) ($plan['total_sheets'] ?? 0);
        $totalRequested = (int) ($plan['total_requested_items'] ?? 0);
        $totalActual = (int) ($plan['total_actual_items'] ?? 0);
        $breakdown = is_array($plan['breakdown'] ?? null) ? $plan['breakdown'] : [];

        $material = trim((string) ($params['material'] ?? 'NHUA'));
        $pricingService = $this->sheetPricing
            ?? (app()->bound(SheetPricingDirectoryContract::class) ? app(SheetPricingDirectoryContract::class) : null);

        $priceDto = ($pricingService !== null && $totalSheets > 0)
            ? $pricingService->resolveSheetPrice($material, $totalSheets, $preset?->code)
            : SheetPriceQuoteDto::notFound(
                strtoupper($material !== '' ? $material : 'NHUA'),
                $totalSheets,
                $totalSheets <= 0 ? ['Kích thước tem vượt quá vùng làm việc của khổ giấy.'] : [],
            );

        $pricePerRequested = $totalRequested > 0 && $priceDto->subtotal > 0 ? round($priceDto->subtotal / $totalRequested, 0) : 0.0;
        $pricePerActual = $totalActual > 0 && $priceDto->subtotal > 0 ? round($priceDto->subtotal / $totalActual, 0) : 0.0;

        return new ImpositionQuoteDto(
            preset: [
                'id'        => $preset?->id,
                'code'      => $preset?->code ?? 'malibu_330x420',
                'name'      => $preset?->name ?? 'Khổ 33×42 cm (Malibu Print Chuẩn)',
                'width_mm'  => (float) $sheetSpec['width_mm'],
                'height_mm' => (float) $sheetSpec['height_mm'],
            ],
            item: [
                'shape'     => $shape,
                'width_mm'  => $layoutDto->effectiveWidthMm,
                'height_mm' => $layoutDto->effectiveHeightMm,
                'gap_x_mm'  => max(0.0, $gapX),
                'gap_y_mm'  => max(0.0, $gapY),
            ],
            layout: [
                'selected_strategy'       => $layoutDto->selectedStrategy,
                'selected_strategy_label' => $this->strategyLabel($layoutDto->selectedStrategy),
                'items_per_sheet'         => $layoutDto->itemsPerSheet,
                'utilization_percent'     => $layoutDto->utilizationPercent,
                'elapsed_ms'              => $layoutDto->elapsedMs,
            ],
            sheetsPlan: [
                'mode'                  => (string) ($plan['mode'] ?? 'single'),
                'multi_item_policy'     => (string) ($plan['multi_item_policy'] ?? $multiItemPolicy),
                'total_requested_items' => $totalRequested,
                'total_sheets'          => $totalSheets,
                'total_actual_items'    => $totalActual,
                'total_surplus_items'   => (int) ($plan['total_surplus_items'] ?? 0),
                'waste_percent'         => (float) ($plan['waste_percent'] ?? 0),
                'breakdown'             => $breakdown,
            ],
            pricing: [
                'found'                         => $priceDto->found,
                'product_id'                    => $priceDto->productId,
                'product_variant_id'            => $priceDto->productVariantId,
                'product_name'                  => $priceDto->productName,
                'variant_name'                  => $priceDto->variantName,
                'sku'                           => $priceDto->sku,
                'material_key'                  => $priceDto->materialKey,
                'unit'                          => $priceDto->unit,
                'unit_price_per_sheet'          => $priceDto->unitPrice,
                'total_amount'                  => $priceDto->subtotal,
                'effective_price_per_requested' => $pricePerRequested,
                'effective_price_per_actual'    => $pricePerActual,
                'matched_tier'                  => $priceDto->matchedTier,
                'warnings'                      => $priceDto->warnings,
            ],
            draftOrderHint: ($priceDto->found && $totalSheets > 0)
                ? [
                    'product_id'         => $priceDto->productId,
                    'product_variant_id' => $priceDto->productVariantId,
                    'quantity'           => $totalSheets,
                    'unit'               => $priceDto->unit,
                    'note_summary'       => $this->buildDraftNoteSummary(
                        $shape,
                        $layoutDto->effectiveWidthMm,
                        $layoutDto->effectiveHeightMm,
                        $layoutDto->itemsPerSheet,
                        $totalSheets,
                        $breakdown,
                    ),
                ]
                : null,
        );
    }

    /**
     * CHỨC NĂNG: Chọn phôi khổ giấy theo ID, mã (`33x42`, `malibu_330x480`...) hoặc mặc định.
     * INPUT : ?int $presetId, ?string $presetCode. OUTPUT: ?ImpositionSheetPreset. SIDE EFFECT: chỉ đọc DB.
     */
    private function resolvePreset(?int $presetId, ?string $presetCode): ?ImpositionSheetPreset
    {
        if ($presetId !== null && $presetId > 0) {
            return $this->presetService->resolveDefaultPreset($presetId);
        }

        if ($presetCode !== null && trim($presetCode) !== '') {
            $needle = Str::ascii(mb_strtolower(trim($presetCode), 'UTF-8'));
            $exact = ImpositionSheetPreset::query()->active()->where('code', trim($presetCode))->first();
            if ($exact !== null) {
                return $exact;
            }

            foreach (ImpositionSheetPreset::query()->active()->orderByDesc('is_default')->get() as $candidate) {
                $codeNorm = Str::ascii(mb_strtolower($candidate->code, 'UTF-8'));
                $nameNorm = Str::ascii(mb_strtolower($candidate->name, 'UTF-8'));
                $dimTag = ((int) round($candidate->width_mm / 10)) . 'x' . ((int) round($candidate->height_mm / 10));
                if (str_contains($codeNorm, $needle) || str_contains($nameNorm, $needle) || str_contains($needle, $dimTag)) {
                    return $candidate;
                }
            }
        }

        return $this->presetService->resolveDefaultPreset();
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa tên hình dạng tiếng Việt/Anh về giá trị enum của Engine.
     * INPUT : string $raw. OUTPUT: string. SIDE EFFECT: không.
     */
    private function normalizeShape(string $raw): string
    {
        $norm = Str::ascii(mb_strtolower(trim($raw), 'UTF-8'));

        return match (true) {
            in_array($norm, ['circle', 'tron', 'hinh tron', 'round'], true) => 'circle',
            in_array($norm, ['ellipse', 'oval', 'elip', 'hinh oval', 'bau duc'], true) => 'ellipse',
            in_array($norm, ['freeform', 'diecut', 'die-cut', 'be hinh', 'cat hinh'], true) => 'freeform',
            default => 'rectangle',
        };
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách nhiều mẫu (JSON string hoặc array) sang mảng `{label, quantity}`.
     * INPUT : mixed $raw. OUTPUT: list<array{label: string, quantity: int}>. SIDE EFFECT: không.
     *
     * @return list<array{label: string, quantity: int}>
     */
    private function normalizeItems(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $clean = [];
        foreach ($raw as $idx => $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $qty = (int) ($entry['quantity'] ?? ($entry['qty'] ?? 0));
            if ($qty < 1) {
                continue;
            }
            $label = trim((string) ($entry['label'] ?? ($entry['name'] ?? ('Mẫu ' . ($idx + 1)))));
            $clean[] = [
                'label'    => $label !== '' ? $label : ('Mẫu ' . ($idx + 1)),
                'quantity' => $qty,
            ];
        }

        return $clean;
    }

    /**
     * CHỨC NĂNG: Chuyển mã chiến lược bình sang mô tả tiếng Việt ngắn gọn.
     * INPUT : string $strategy. OUTPUT: string. SIDE EFFECT: không.
     */
    private function strategyLabel(string $strategy): string
    {
        return match ($strategy) {
            'grid_0'            => 'Lưới thẳng 0°',
            'grid_90'           => 'Lưới xoay 90°',
            'guillotine_2block' => 'Ghép 2 khối Guillotine (0° + 90°)',
            'circle_grid'       => 'Lưới vuông tròn',
            'honeycomb_h'       => 'Tổ ong so le ngang 60°',
            'honeycomb_v'       => 'Tổ ong so le dọc 90°',
            'honeycomb_var_h'   => 'Tổ ong giãn bước tối ưu (ngang)',
            'honeycomb_var_v'   => 'Tổ ong giãn bước tối ưu (dọc)',
            default             => $strategy,
        };
    }

    /**
     * CHỨC NĂNG: Tạo chuỗi tóm tắt quy cách & bảng chia tờ gắn vào ghi chú đơn nháp.
     * INPUT : Hình dạng, kích thước hiệu dụng, số con/tờ, tổng tờ và bảng breakdown.
     * OUTPUT: string. SIDE EFFECT: không.
     *
     * @param  list<array<string, mixed>>  $breakdown
     */
    private function buildDraftNoteSummary(
        string $shape,
        float $widthMm,
        float $heightMm,
        int $itemsPerSheet,
        int $totalSheets,
        array $breakdown,
    ): string {
        $shapeText = match ($shape) {
            'circle'   => "tròn Ø{$widthMm}mm",
            'ellipse'  => "oval {$widthMm}×{$heightMm}mm",
            'freeform' => "bế hình {$widthMm}×{$heightMm}mm",
            default    => "{$widthMm}×{$heightMm}mm",
        };

        $base = "In tem {$shapeText} ({$itemsPerSheet} con/tờ, tổng {$totalSheets} tờ)";
        if (count($breakdown) > 1) {
            $parts = array_map(
                static fn (array $b): string => ($b['label'] ?? 'Mẫu') . ': ' . ($b['sheets_needed'] ?? 0) . ' tờ (' . ($b['actual_qty'] ?? 0) . ' tem)',
                $breakdown,
            );
            $base .= ' — Tách tờ: ' . implode('; ', $parts);
        }

        return $base;
    }
}
