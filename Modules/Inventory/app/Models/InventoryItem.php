<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Identity\Models\User;
use Modules\Inventory\Enums\InventoryStockStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `inventory_items` (tồn kho SKU xưởng).
 * =====================================================================
 */
class InventoryItem extends Model
{
    use SoftDeletes;

    protected $table = 'inventory_items';

    protected $fillable = [
        'item_key',
        'product_id',
        'product_variant_id',
        'sku',
        'product_name',
        'variant_name',
        'unit',
        'on_hand_qty',
        'reserved_qty',
        'available_qty',
        'low_stock_threshold',
        'note',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'product_id'          => 'integer',
            'product_variant_id'  => 'integer',
            'on_hand_qty'         => 'integer',
            'reserved_qty'        => 'integer',
            'available_qty'       => 'integer',
            'low_stock_threshold' => 'integer',
            'created_by'          => 'integer',
            'updated_by'          => 'integer',
        ];
    }

    public static function makeItemKey(int $productId, ?int $variantId = null): string
    {
        return $variantId !== null && $variantId > 0
            ? "V:{$variantId}"
            : "P:{$productId}";
    }

    public function stockStatus(): InventoryStockStatus
    {
        $available = (int) $this->available_qty;
        if ($available <= 0) {
            return InventoryStockStatus::OutOfStock;
        }

        if ($available <= (int) $this->low_stock_threshold) {
            return InventoryStockStatus::LowStock;
        }

        return InventoryStockStatus::InStock;
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class, 'inventory_item_id')->orderByDesc('id');
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(OrderInventoryReservation::class, 'inventory_item_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
        $like = "%{$escaped}%";

        return $query->where(function (Builder $sub) use ($like): void {
            $sub->where('product_name', 'like', $like)
                ->orWhere('variant_name', 'like', $like)
                ->orWhere('sku', 'like', $like);
        });
    }

    public function scopeStockStatusFilter(Builder $query, ?string $status): Builder
    {
        $clean = trim((string) $status);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return match ($clean) {
            InventoryStockStatus::OutOfStock->value => $query->where('available_qty', '<=', 0),
            InventoryStockStatus::LowStock->value   => $query->where('available_qty', '>', 0)
                ->whereColumn('available_qty', '<=', 'low_stock_threshold'),
            InventoryStockStatus::InStock->value    => $query->where('available_qty', '>', 0)
                ->whereColumn('available_qty', '>', 'low_stock_threshold'),
            default => $query,
        };
    }
}
