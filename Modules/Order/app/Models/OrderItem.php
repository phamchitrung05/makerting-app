<?php

namespace Modules\Order\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Traits\HasMediaSlots;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho dòng sản phẩm `order_items`.
 * =====================================================================
 */
class OrderItem extends Model
{
    use HasMediaSlots;

    /** Ánh xạ alias -> tên slot đầy đủ cho `HasMediaSlots`. */
    protected array $mediaSlots = [
        'attachments' => 'order_item.attachments',
    ];

    protected $table = 'order_items';

    protected $fillable = [
        'order_id',
        'product_id',
        'product_variant_id',
        'product_name',
        'variant_name',
        'sku',
        'unit',
        'quantity',
        'unit_price',
        'line_total',
        'specifications_note',
        'note',
        'product_service_id',
        'service_name',
        'service_unit_price',
        'service_total',
        'sort_order',
    ];

    /**
     * CHỨC NĂNG: Cast kiểu dữ liệu cho số lượng, giá tiền và ID liên kết.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'order_id'           => 'integer',
            'product_id'         => 'integer',
            'product_variant_id' => 'integer',
            'product_service_id' => 'integer',
            'quantity'           => 'integer',
            'unit_price'         => 'float',
            'line_total'         => 'float',
            'service_unit_price' => 'float',
            'service_total'      => 'float',
            'sort_order'         => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Đơn hàng cha sở hữu dòng sản phẩm này.
     * INPUT: không. OUTPUT: BelongsTo<Order, OrderItem>.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * CHỨC NĂNG: Liên kết 1-N tới danh sách tệp đính kèm riêng của từng dòng (`order_item.attachments`).
     * INPUT: không. OUTPUT: MorphMany<MediaAssetUsage, OrderItem>.
     */
    public function attachmentUsages(): MorphMany
    {
        return $this->morphMany(MediaAssetUsage::class, 'linkable')
            ->where('slot', 'order_item.attachments')
            ->orderBy('sort_order');
    }
}
