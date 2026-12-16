<?php

namespace Modules\Shipping\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa từng dòng sản phẩm trong phiếu giao (`ShipmentItem`).
 * =====================================================================
 *
 * Kèm theo mã lô `stock_code`, số lượng còn lại hiện tại trên `CustomerStock`
 * (nếu là xuất kho ký gửi) và mã đơn nguồn để UI hiển thị trực quan.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuẩn hóa JSON dòng hàng xuất giao.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `ShipmentItem` (đã/chưa load `customerStock`, `order`).
 * - OUTPUT: Mảng JSON cho API `Shipping`.
 * =====================================================================
 */
class ShipmentItemResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển model `ShipmentItem` sang mảng JSON cho API.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $stock = $this->whenLoaded('customerStock');
        $order = $this->whenLoaded('order');

        return [
            'id'                => $this->id,
            'shipment_id'       => $this->shipment_id,
            'customer_stock_id' => $this->customer_stock_id,
            'stock_code'        => $stock?->stock_code,
            'stock_remaining_qty' => $stock ? (int) $stock->remaining_qty : null,
            'stock_status'      => $stock?->status,
            'order_id'          => $this->order_id,
            'order_code'        => $order?->order_code,
            'order_item_id'     => $this->order_item_id,
            'product_name'      => $this->product_name,
            'variant_name'      => $this->variant_name,
            'sku'               => $this->sku,
            'unit'              => $this->unit,
            'quantity'          => (int) $this->quantity,
            'note'              => $this->note,
        ];
    }
}
