<?php

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `product_variants`.
 * =====================================================================
 *
 * Đại diện cho từng biến thể cụ thể của một sản phẩm (kích thước, chất liệu,
 * định mức số lượng, màu sắc...) kèm mã SKU, giá bán, MOQ và tồn kho riêng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu số, giá, `is_default`, `is_active`, `sort_order`.
 * - product(): quan hệ `BelongsTo` về sản phẩm cha `Product`.
 * - scopeActive(): lọc các biến thể đang mở bán.
 * =====================================================================
 */
class ProductVariant extends Model
{
    protected $table = 'product_variants';

    protected $fillable = [
        'product_id',
        'name',
        'sku',
        'price',
        'compare_at_price',
        'unit',
        'min_order_qty',
        'stock_qty',
        'is_default',
        'is_active',
        'sort_order',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu dữ liệu số học và boolean cho biến thể.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'product_id'       => 'integer',
            'price'            => 'float',
            'compare_at_price' => 'float',
            'min_order_qty'    => 'integer',
            'stock_qty'        => 'integer',
            'is_default'       => 'boolean',
            'is_active'        => 'boolean',
            'sort_order'       => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Sản phẩm cha sở hữu biến thể này.
     * INPUT: không. OUTPUT: BelongsTo<Product, ProductVariant>.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    /**
     * CHỨC NĂNG: Các mốc giá theo số lượng của biến thể SKU này (sắp xếp `min_qty` tăng dần).
     * INPUT: không. OUTPUT: HasMany<ProductPriceTier, ProductVariant>.
     */
    public function priceTiers(): HasMany
    {
        return $this->hasMany(ProductPriceTier::class, 'product_variant_id')
            ->orderBy('min_qty')
            ->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Chỉ lấy các biến thể đang bật bán (`is_active = true`).
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
