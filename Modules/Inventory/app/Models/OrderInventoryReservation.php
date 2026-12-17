<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lưu số lượng đang giữ chỗ (`reserved_qty`) của từng Đơn hàng cho từng SKU.
 * =====================================================================
 */
class OrderInventoryReservation extends Model
{
    protected $table = 'order_inventory_reservations';

    protected $fillable = [
        'order_id',
        'inventory_item_id',
        'reserved_qty',
    ];

    protected function casts(): array
    {
        return [
            'order_id'          => 'integer',
            'inventory_item_id' => 'integer',
            'reserved_qty'      => 'integer',
        ];
    }

    public function inventoryItem(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
