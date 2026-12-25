<?php

namespace Modules\Product\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Core\Contracts\SheetPricingDirectoryContract;
use Modules\Core\DTOs\SheetPriceQuoteDto;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductPriceTier;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `SheetPricingDirectoryContract` trong `Product`.
 * =====================================================================
 *
 * Tra cứu biến thể Decal tính theo tờ (`DC-A3`), khớp chất liệu linh hoạt
 * (`NHUA`, `GIAY`, `TRONG`, `KRAFT`, `XI_BAC`, `HOLO`) và bảo vệ đơn lớn
 * vượt bậc tối đa (`> 50 tờ`) bằng cách áp bậc sỉ cao nhất kèm cảnh báo.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - resolveSheetPrice(): trả `SheetPriceQuoteDto` cho chất liệu & tổng tờ.
 * - listAvailableMaterials(): liệt kê danh sách chất liệu decal theo tờ.
 * - fetchSheetProducts(): truy vấn sản phẩm `DC-A3`/decal theo tờ đang bán.
 * - findBestMatch(): chấm điểm khớp biến thể theo SKU/từ đồng nghĩa chất liệu.
 * - resolveTierWithOverflowGuard(): khớp bậc giá + bảo vệ vượt mốc `max_qty`.
 * - normalizeMaterialKey(): chuẩn hóa chuỗi chất liệu đầu vào về mã chuẩn.
 * =====================================================================
 */
class SheetPricingDirectoryService implements SheetPricingDirectoryContract
{
    /** @var array<string, list<string>> */
    private const MATERIAL_SYNONYMS = [
        'NHUA'   => ['nhua', 'nhựa', 'sua', 'sữa', 'chong nuoc', 'chống nước', 'pvc', 'pp', 'decal nhua'],
        'GIAY'   => ['giay', 'giấy', 'thuong', 'thường', 'decal giay', 'paper'],
        'TRONG'  => ['trong', 'trong suot', 'trong suốt', 'clear', 'transparent', 'decal trong'],
        'KRAFT'  => ['kraft', 'da bo', 'da bò', 'nau', 'nâu'],
        'XI_BAC' => ['xi bac', 'xi bạc', 'bac', 'bạc', 'nhu bac', 'metallic', 'silver'],
        'HOLO'   => ['7 mau', '7 màu', 'hologram', 'cau vong', 'cầu vồng', 'chuyen sac'],
    ];

    /**
     * CHỨC NĂNG: Tra cứu đơn giá theo bậc số tờ của sản phẩm Decal tính theo tờ (`DC-A3`).
     * INPUT : string $material, int $totalSheets, ?string $sheetCode.
     * OUTPUT: SheetPriceQuoteDto (bất biến). SIDE EFFECT: chỉ đọc DB.
     */
    public function resolveSheetPrice(string $material, int $totalSheets, ?string $sheetCode = null): SheetPriceQuoteDto
    {
        $sheets = max(1, $totalSheets);
        $materialKey = $this->normalizeMaterialKey($material);
        $matched = $this->findBestMatch($this->fetchSheetProducts(), $material, $materialKey, $sheetCode);

        if ($matched === null) {
            return SheetPriceQuoteDto::notFound(
                $materialKey,
                $sheets,
                ['Chưa tìm thấy sản phẩm bảng giá Decal theo tờ (DC-A3) phù hợp trong danh mục sản phẩm.'],
            );
        }

        /** @var Product $product */
        $product = $matched['product'];
        /** @var ?ProductVariant $variant */
        $variant = $matched['variant'];

        $tiers = $variant !== null && $variant->priceTiers->isNotEmpty()
            ? $variant->priceTiers
            : $product->priceTiers;

        $basePrice = $variant !== null ? (float) $variant->price : (float) $product->price;
        $resolved = $this->resolveTierWithOverflowGuard($tiers, $sheets, $basePrice);

        $unitPrice = $resolved['unit_price'];
        $subtotal = round($unitPrice * $sheets, 2);

        return new SheetPriceQuoteDto(
            found: true,
            productId: (int) $product->id,
            productVariantId: $variant !== null ? (int) $variant->id : null,
            productName: (string) $product->name,
            variantName: $variant !== null ? (string) $variant->name : null,
            sku: (string) ($variant?->sku ?: $product->sku ?: ''),
            materialKey: $materialKey,
            unit: (string) ($variant?->unit ?: $product->unit ?: 'tờ'),
            totalSheets: $sheets,
            unitPrice: $unitPrice,
            subtotal: $subtotal,
            matchedTier: $resolved['matched_tier'],
            allTiers: $resolved['all_tiers'],
            warnings: $resolved['warnings'],
        );
    }

    /**
     * CHỨC NĂNG: Liệt kê các biến thể/sản phẩm Decal tính theo tờ đang hoạt động.
     * INPUT : không. OUTPUT: list<array<string, mixed>>. SIDE EFFECT: chỉ đọc DB.
     */
    public function listAvailableMaterials(): array
    {
        $rows = [];
        foreach ($this->fetchSheetProducts() as $product) {
            if ($product->variants->isNotEmpty()) {
                foreach ($product->variants as $variant) {
                    $rows[] = [
                        'product_id'         => (int) $product->id,
                        'product_variant_id' => (int) $variant->id,
                        'sku'                => $variant->sku ?: $product->sku,
                        'name'               => trim($product->name . ' — ' . $variant->name),
                        'base_price'         => (float) $variant->price,
                        'unit'               => (string) ($variant->unit ?: $product->unit ?: 'tờ'),
                    ];
                }
            } else {
                $rows[] = [
                    'product_id'         => (int) $product->id,
                    'product_variant_id' => null,
                    'sku'                => $product->sku,
                    'name'               => (string) $product->name,
                    'base_price'         => (float) $product->price,
                    'unit'               => (string) ($product->unit ?: 'tờ'),
                ];
            }
        }

        return $rows;
    }

    /**
     * CHỨC NĂNG: Truy vấn danh sách sản phẩm Decal theo tờ đang active (eager load `variants.priceTiers`, `priceTiers`).
     * INPUT : không. OUTPUT: Collection<int, Product>. SIDE EFFECT: chỉ đọc DB.
     *
     * @return Collection<int, Product>
     */
    private function fetchSheetProducts(): Collection
    {
        return Product::query()
            ->where('status', ProductStatus::Active->value)
            ->where(static function ($q): void {
                $q->where('sku', 'like', 'DC-A3%')
                    ->orWhere('sku', 'like', 'DC-%')
                    ->orWhere(static function ($q2): void {
                        $q2->where('name', 'like', '%decal%')
                            ->where(static function ($q3): void {
                                $q3->where('name', 'like', '%A3%')
                                    ->orWhere('unit', 'like', '%tờ%');
                            });
                    });
            })
            ->with([
                'priceTiers',
                'variants' => static fn ($vq) => $vq->where('is_active', true)->orderBy('sort_order')->with('priceTiers'),
            ])
            ->orderByRaw("CASE WHEN sku LIKE 'DC-A3%' THEN 0 WHEN sku LIKE 'DC-%' THEN 1 ELSE 2 END")
            ->orderBy('id')
            ->get();
    }

    /**
     * CHỨC NĂNG: Chấm điểm khớp biến thể Decal sát nhất theo SKU, mã chất liệu và từ đồng nghĩa.
     * INPUT : Collection<int, Product> $products, string $rawMaterial, string $materialKey, ?string $sheetCode.
     * OUTPUT: ?array{product: Product, variant: ?ProductVariant}. SIDE EFFECT: không.
     *
     * @param  Collection<int, Product>  $products
     * @return ?array{product: Product, variant: ?ProductVariant}
     */
    private function findBestMatch(
        Collection $products,
        string $rawMaterial,
        string $materialKey,
        ?string $sheetCode,
    ): ?array {
        if ($products->isEmpty()) {
            return null;
        }

        $rawNorm = Str::ascii(mb_strtolower(trim($rawMaterial), 'UTF-8'));
        $synonyms = self::MATERIAL_SYNONYMS[$materialKey] ?? ($rawNorm !== '' ? [$rawNorm] : []);
        $sheetHint = $sheetCode ? Str::ascii(mb_strtolower($sheetCode, 'UTF-8')) : '';

        $best = null;
        $bestScore = -1;

        foreach ($products as $product) {
            $productText = Str::ascii(mb_strtolower(($product->sku ?? '') . ' ' . $product->name, 'UTF-8'));
            $isDcA3 = str_starts_with(strtoupper((string) $product->sku), 'DC-A3');

            $entries = $product->variants->isNotEmpty()
                ? $product->variants->map(static fn (ProductVariant $v): array => ['product' => $product, 'variant' => $v])
                : collect([['product' => $product, 'variant' => null]]);

            foreach ($entries as $entry) {
                /** @var ?ProductVariant $variant */
                $variant = $entry['variant'];
                $haystack = $productText . ' ' . Str::ascii(mb_strtolower(($variant?->sku ?? '') . ' ' . ($variant?->name ?? ''), 'UTF-8'));

                $score = $isDcA3 ? 20 : 5;
                if ($rawNorm !== '' && $variant !== null && strcasecmp((string) $variant->sku, trim($rawMaterial)) === 0) {
                    $score += 100;
                }
                if ($materialKey !== '' && str_contains(strtoupper($haystack), $materialKey)) {
                    $score += 40;
                }
                foreach ($synonyms as $syn) {
                    $synAscii = Str::ascii(mb_strtolower($syn, 'UTF-8'));
                    if ($synAscii !== '' && str_contains($haystack, $synAscii)) {
                        $score += 30;
                        break;
                    }
                }
                if ($sheetHint !== '' && str_contains($haystack, $sheetHint)) {
                    $score += 10;
                }
                if ($variant !== null && $variant->is_default) {
                    $score += 1;
                }

                if ($score > $bestScore) {
                    $bestScore = $score;
                    $best = $entry;
                }
            }
        }

        return $best;
    }

    /**
     * CHỨC NĂNG: Khớp bậc giá `min_qty..max_qty`; nếu vượt mốc tối đa thì tự áp bậc sỉ cao nhất kèm cảnh báo.
     * INPUT : Collection<int, ProductPriceTier> $tiers, int $sheets, float $basePrice.
     * OUTPUT: array{unit_price: float, matched_tier: ?array, all_tiers: list<array>, warnings: list<string>}.
     * SIDE EFFECT: không.
     *
     * @param  Collection<int, ProductPriceTier>  $tiers
     * @return array{
     *   unit_price: float,
     *   matched_tier: ?array{min_qty: int, max_qty: ?int, price: float, is_overflow_fallback: bool},
     *   all_tiers: list<array{min_qty: int, max_qty: ?int, price: float}>,
     *   warnings: list<string>
     * }
     */
    private function resolveTierWithOverflowGuard(Collection $tiers, int $sheets, float $basePrice): array
    {
        $sorted = $tiers->sortBy('min_qty')->values();
        $allTiers = $sorted->map(static fn (ProductPriceTier $t): array => [
            'min_qty' => (int) $t->min_qty,
            'max_qty' => $t->max_qty !== null ? (int) $t->max_qty : null,
            'price'   => (float) $t->price,
        ])->all();

        $warnings = [];
        $exactMatch = null;
        foreach ($sorted as $tier) {
            $min = (int) $tier->min_qty;
            $max = $tier->max_qty !== null ? (int) $tier->max_qty : null;
            if ($min > 0 && $sheets >= $min && ($max === null || $sheets <= $max)) {
                $exactMatch = $tier;
            }
        }

        if ($exactMatch !== null) {
            return [
                'unit_price'   => max(0.0, (float) $exactMatch->price),
                'matched_tier' => [
                    'min_qty'              => (int) $exactMatch->min_qty,
                    'max_qty'              => $exactMatch->max_qty !== null ? (int) $exactMatch->max_qty : null,
                    'price'                => (float) $exactMatch->price,
                    'is_overflow_fallback' => false,
                ],
                'all_tiers' => $allTiers,
                'warnings'  => $warnings,
            ];
        }

        $highestTier = $sorted->filter(static fn (ProductPriceTier $t): bool => (float) $t->price > 0)->last();
        if ($highestTier !== null && $sheets > (int) ($highestTier->max_qty ?? $highestTier->min_qty)) {
            $maxLabel = $highestTier->max_qty ?? $highestTier->min_qty;
            $formatted = number_format((float) $highestTier->price, 0, ',', '.');
            $warnings[] = "Tổng {$sheets} tờ vượt bậc niêm yết cao nhất ({$maxLabel} tờ); đang tạm áp đơn giá bậc sỉ cao nhất ({$formatted}đ/tờ).";

            return [
                'unit_price'   => (float) $highestTier->price,
                'matched_tier' => [
                    'min_qty'              => (int) $highestTier->min_qty,
                    'max_qty'              => $highestTier->max_qty !== null ? (int) $highestTier->max_qty : null,
                    'price'                => (float) $highestTier->price,
                    'is_overflow_fallback' => true,
                ],
                'all_tiers' => $allTiers,
                'warnings'  => $warnings,
            ];
        }

        if ($basePrice <= 0) {
            $warnings[] = 'Sản phẩm chưa thiết lập đơn giá/tờ > 0đ; cần nhân viên kiểm tra bảng giá.';
        }

        return [
            'unit_price'   => max(0.0, $basePrice),
            'matched_tier' => null,
            'all_tiers'    => $allTiers,
            'warnings'     => $warnings,
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mô tả chất liệu tiếng Việt/Anh sang mã khóa (`NHUA`, `GIAY`, `TRONG`...).
     * INPUT : string $raw. OUTPUT: string. SIDE EFFECT: không.
     */
    private function normalizeMaterialKey(string $raw): string
    {
        $norm = Str::ascii(mb_strtolower(trim($raw), 'UTF-8'));
        if ($norm === '') {
            return 'NHUA';
        }

        foreach (self::MATERIAL_SYNONYMS as $key => $words) {
            if ($norm === strtolower($key)) {
                return $key;
            }
            foreach ($words as $word) {
                if (str_contains($norm, Str::ascii(mb_strtolower($word, 'UTF-8')))) {
                    return $key;
                }
            }
        }

        return strtoupper(Str::slug($norm, '_'));
    }
}
