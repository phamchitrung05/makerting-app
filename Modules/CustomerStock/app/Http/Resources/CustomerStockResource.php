<?php

namespace Modules\CustomerStock\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\CustomerStock\Models\CustomerStock;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu lô hàng ký gửi `CustomerStock` trả về API Admin.
 * =====================================================================
 *
 * Kèm thông tin live của `Customer`, mã `Order`, phần trăm tiến độ đã giao
 * và danh sách sổ cái `movements` (khi được eager-load ở trang chi tiết).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): định dạng JSON lô kho ký gửi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `CustomerStock` và HTTP `Request`.
 * - OUTPUT: array<string, mixed>.
 * =====================================================================
 *
 * @mixin CustomerStock
 */
class CustomerStockResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển đổi `CustomerStock` sang mảng JSON phục vụ danh sách và chi tiết.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có (đọc quan hệ đã load hoặc query fallback an toàn).
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->resource->statusEnum();
        $customer = $this->resource->relationLoaded('customer')
            ? $this->customer
            : $this->customer()->first();
        $order = $this->resource->relationLoaded('order')
            ? $this->order
            : $this->order()->first();

        $initial = max(0, (int) $this->initial_qty);
        $delivered = max(0, (int) $this->delivered_qty);
        $remaining = max(0, (int) $this->remaining_qty);
        $dispatchedPercent = $initial > 0
            ? min(100, (int) round(($delivered / $initial) * 100))
            : 0;

        return [
            'id'                 => (int) $this->id,
            'stock_code'         => $this->stock_code,
            'customer_id'        => $this->customer_id ? (int) $this->customer_id : null,
            'customer'           => $customer ? [
                'id'    => (int) $customer->id,
                'name'  => $customer->name,
                'phone' => (string) ($customer->phone ?? ''),
            ] : null,
            'customer_name'      => $customer?->name,
            'customer_phone'     => $customer?->phone,
            'order_id'           => (int) $this->order_id,
            'order_code'         => $order?->order_code,
            'order_item_id'      => (int) $this->order_item_id,
            'product_id'         => $this->product_id ? (int) $this->product_id : null,
            'product_variant_id' => $this->product_variant_id ? (int) $this->product_variant_id : null,
            'product_name'       => $this->product_name,
            'variant_name'       => $this->variant_name,
            'sku'                => $this->sku,
            'unit'               => (string) ($this->unit ?: 'cái'),
            'initial_qty'        => $initial,
            'delivered_qty'      => $delivered,
            'remaining_qty'      => $remaining,
            'dispatched_percent' => $dispatchedPercent,
            'status'             => $statusEnum->value,
            'status_label'       => $statusEnum->label(),
            'status_color'       => $statusEnum->color(),
            'status_icon'        => $statusEnum->icon(),
            'stocked_at'         => $this->stocked_at?->toIso8601String(),
            'last_dispatched_at' => $this->last_dispatched_at?->toIso8601String(),
            'depleted_at'        => $this->depleted_at?->toIso8601String(),
            'note'               => $this->note,
            'movements'          => $this->whenLoaded('movements', fn (): array => CustomerStockMovementResource::collection($this->movements)->resolve($request)),
            'created_at'         => $this->created_at?->toIso8601String(),
            'updated_at'         => $this->updated_at?->toIso8601String(),
        ];
    }
}
