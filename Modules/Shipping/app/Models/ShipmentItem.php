<?php

namespace Modules\Shipping\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `shipment_items` (chi tiết dòng xuất/giao hàng).
 * =====================================================================
 *
 * Liên kết từng dòng sản phẩm của phiếu giao tới lô `CustomerStock` (nếu là xuất
 * kho ký gửi) hoặc `OrderItem` (nếu là giao thẳng đơn lấy 1 lần).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - shipment() / customerStock() / order() / orderItem(): quan hệ Eloquent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng `shipment_items`.
 * - OUTPUT: Model `ShipmentItem`.
 * =====================================================================
 */
class ShipmentItem extends Model
{
    protected $table = 'shipment_items';

    protected $fillable = [
        'shipment_id',
        'customer_stock_id',
        'order_id',
        'order_item_id',
        'product_name',
        'variant_name',
        'sku',
        'unit',
        'quantity',
        'note',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo cast chuẩn cho số lượng và khóa ngoại.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'shipment_id'       => 'integer',
            'customer_stock_id' => 'integer',
            'order_id'          => 'integer',
            'order_item_id'     => 'integer',
            'quantity'          => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phiếu xuất/giao hàng cha chứa dòng hàng này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Shipment, ShipmentItem>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function shipment(): BelongsTo
    {
        return $this->belongsTo(Shipment::class, 'shipment_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lô hàng ký gửi nguồn được trích xuất trong dòng này (nếu có).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<CustomerStock, ShipmentItem>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function customerStock(): BelongsTo
    {
        return $this->belongsTo(CustomerStock::class, 'customer_stock_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đơn hàng nguồn của dòng hàng này (nếu gắn trực tiếp).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<Order, ShipmentItem>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dòng sản phẩm đơn hàng nguồn của dòng xuất này (nếu có).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<OrderItem, ShipmentItem>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function orderItem(): BelongsTo
    {
        return $this->belongsTo(OrderItem::class, 'order_item_id');
    }
}
