<?php

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `product_price_tiers`.
 * =====================================================================
 *
 * Lưu các mốc đơn giá theo số lượng (`min_qty` -> `price`) cho từng SKU
 * biến thể (`product_variant_id != null`) hoặc sản phẩm đơn lẻ (`null`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu số học cho `min_qty`, `price` và khóa ngoại.
 * - product() / variant(): quan hệ về `Product` và `ProductVariant`.
 * - resolvePriceForQuantity(): chọn đơn giá của mốc cao nhất có `min_qty <= $quantity`.
 * =====================================================================
 */
class ProductPriceTier extends Model
{
    protected $table = 'product_price_tiers';

    protected $fillable = [
        'product_id',
        'product_variant_id',
        'min_qty',
        'max_qty',
        'price',
        'note',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu dữ liệu số học cho bảng mốc giá.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'product_id'         => 'integer',
            'product_variant_id' => 'integer',
            'min_qty'            => 'integer',
            'max_qty'            => 'integer',
            'price'              => 'float',
        ];
    }

    /**
     * CHỨC NĂNG: Sản phẩm cha sở hữu mốc giá này.
     * INPUT: không. OUTPUT: BelongsTo<Product, ProductPriceTier>.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * CHỨC NĂNG: Biến thể SKU áp dụng mốc giá này (`null` nếu áp dụng cho SP đơn lẻ).
     * INPUT: không. OUTPUT: BelongsTo<ProductVariant, ProductPriceTier>.
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    /**
     * CHỨC NĂNG: Trả đơn giá phù hợp từ danh sách khoảng giá theo số lượng đặt hàng.
     * Khớp khi `min_qty <= $quantity` và (`max_qty` là null hoặc `$quantity <= max_qty`).
     * Nếu không khớp khoảng nào, fallback về `$fallbackPrice`.
     *
     * @param  iterable<int, self|array<string, mixed>>  $tiers
     */
    public static function resolvePriceForQuantity(iterable $tiers, int $quantity, float $fallbackPrice): float
    {
        $qty = max(1, $quantity);
        $bestMinQty = -1;
        $bestPrice = null;

        foreach ($tiers as $tier) {
            $minQty = $tier instanceof self ? (int) $tier->min_qty : (int) ($tier['min_qty'] ?? 0);
            $rawMax = $tier instanceof self ? $tier->max_qty : ($tier['max_qty'] ?? null);
            $maxQty = ($rawMax !== null && $rawMax !== '' && is_numeric($rawMax)) ? (int) $rawMax : null;
            $price = $tier instanceof self ? (float) $tier->price : (float) ($tier['price'] ?? 0);

            if ($minQty > 0 && $minQty <= $qty && ($maxQty === null || $qty <= $maxQty) && $minQty > $bestMinQty) {
                $bestMinQty = $minQty;
                $bestPrice = max(0, $price);
            }
        }

        return $bestPrice !== null ? $bestPrice : max(0, $fallbackPrice);
    }

    /**
     * CHỨC NĂNG: Kiểm tra hợp lệ `max_qty >= min_qty` và chặn chồng lấp khoảng số lượng
     * trong cùng 1 bảng giá (`max_qty = null` được coi là không giới hạn trên / `+∞`).
     *
     * @param  array<int|string, mixed>  $tiers
     * @return list<array{index: int|string, field: string, message: string}>
     */
    public static function findRangeOverlapErrors(array $tiers): array
    {
        $errors = [];
        $validRanges = [];

        foreach ($tiers as $idx => $tier) {
            if (! is_array($tier)) {
                continue;
            }

            $rawMin = $tier['min_qty'] ?? null;
            if (! is_numeric($rawMin) || (int) $rawMin < 1) {
                continue;
            }
            $minQty = (int) $rawMin;

            $rawMax = $tier['max_qty'] ?? null;
            $hasMax = $rawMax !== null && $rawMax !== '';
            $maxQty = null;

            if ($hasMax) {
                if (! is_numeric($rawMax) || (int) $rawMax < 1) {
                    continue;
                }
                $maxQty = (int) $rawMax;

                if ($maxQty < $minQty) {
                    $errors[] = [
                        'index'   => $idx,
                        'field'   => 'max_qty',
                        'message' => "Số lượng tối đa ({$maxQty}) phải lớn hơn hoặc bằng số lượng tối thiểu ({$minQty}).",
                    ];

                    continue;
                }
            }

            $end = $maxQty ?? PHP_INT_MAX;
            $currLabel = $maxQty === null ? "{$minQty}+" : "{$minQty}–{$maxQty}";

            foreach ($validRanges as $prev) {
                if ($minQty <= $prev['end'] && $prev['start'] <= $end) {
                    $errors[] = [
                        'index'   => $idx,
                        'field'   => 'min_qty',
                        'message' => "Khoảng số lượng {$currLabel} bị chồng lấp với khoảng {$prev['label']}.",
                    ];
                    break;
                }
            }

            $validRanges[] = [
                'start' => $minQty,
                'end'   => $end,
                'label' => $currLabel,
            ];
        }

        return $errors;
    }
}
