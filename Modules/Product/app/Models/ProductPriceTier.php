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
     * CHỨC NĂNG: Trả đơn giá phù hợp từ danh sách mốc giá theo số lượng đặt hàng.
     * Ưu tiên mốc có `min_qty <= $quantity` lớn nhất; nếu không có mốc nào khớp trả `$fallbackPrice`.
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
            $price = $tier instanceof self ? (float) $tier->price : (float) ($tier['price'] ?? 0);

            if ($minQty > 0 && $minQty <= $qty && $minQty > $bestMinQty) {
                $bestMinQty = $minQty;
                $bestPrice = max(0, $price);
            }
        }

        return $bestPrice !== null ? $bestPrice : max(0, $fallbackPrice);
    }
}
