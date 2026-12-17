<?php

namespace Modules\CustomerStock\Actions;

use Illuminate\Support\Facades\DB;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Models\CustomerStockMovement;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Single Action nhập tự động đơn hàng ký gửi đã hoàn thành vào Kho ký gửi.
 * =====================================================================
 *
 * Thực thi idempotent trong `DB::transaction` + `lockForUpdate()` theo từng
 * `order_item_id` để chống tạo trùng mặt hàng khi hoàn thành lại đơn, đồng thời
 * khôi phục dòng từng thu hồi (`cancelled`, `delivered_qty = 0`) về `in_stock`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(int $orderId, ?int $userId): thực thi nhập kho / khôi phục theo đơn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ID đơn hàng `$orderId` và ID người thao tác `$userId`.
 * - OUTPUT: Mảng `CustomerStock` vừa được tạo mới hoặc khôi phục.
 * =====================================================================
 */
class IngestConsignmentOrderAction
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Nhập từng dòng sản phẩm của đơn ký gửi đã hoàn thành vào `customer_stocks`.
     * =====================================================================
     *
     * INPUT: int $orderId, ?int $userId.
     * OUTPUT: array<int, CustomerStock>.
     * SIDE EFFECT: Ghi bảng `customer_stocks` và `customer_stock_movements`.
     * EXCEPTION/TRANSACTION: Chạy trong `DB::transaction` kèm khóa `lockForUpdate()`.
     * =====================================================================
     */
    public function handle(int $orderId, ?int $userId = null): array
    {
        return DB::transaction(function () use ($orderId, $userId): array {
            /** @var Order|null $order */
            $order = Order::query()
                ->with('items')
                ->lockForUpdate()
                ->find($orderId);

            if (
                ! $order
                || (string) $order->order_type !== OrderType::Consignment->value
                || (string) $order->status !== OrderStatus::Completed->value
            ) {
                return [];
            }

            $ingested = [];
            $now = now();

            foreach ($order->items as $item) {
                $qty = max(0, (int) $item->quantity);
                if ($qty <= 0) {
                    continue;
                }

                /** @var CustomerStock|null $existing */
                $existing = CustomerStock::withTrashed()
                    ->where('order_item_id', $item->id)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    if ($existing->trashed()) {
                        $existing->restore();
                    }

                    if ($existing->status === CustomerStockStatus::Cancelled->value && (int) $existing->delivered_qty === 0) {
                        $restoreQty = (int) $existing->initial_qty;
                        $existing->update([
                            'customer_id'   => $order->customer_id,
                            'remaining_qty' => $restoreQty,
                            'status'        => CustomerStockStatus::InStock->value,
                            'depleted_at'   => null,
                            'updated_by'    => $userId,
                        ]);

                        CustomerStockMovement::query()->create([
                            'customer_stock_id' => $existing->id,
                            'type'              => CustomerStockMovementType::ReturnIn->value,
                            'qty_delta'         => $restoreQty,
                            'balance_after'     => $restoreQty,
                            'reference_type'    => 'order',
                            'reference_id'      => $order->id,
                            'note'              => "Mở lại hàng ký gửi từ đơn {$order->order_code}",
                            'created_by'        => $userId,
                            'created_at'        => $now,
                        ]);

                        $ingested[] = $existing->fresh();
                    }

                    continue;
                }

                $stock = CustomerStock::query()->create([
                    'customer_id'        => $order->customer_id,
                    'order_id'           => $order->id,
                    'order_item_id'      => $item->id,
                    'product_id'         => $item->product_id,
                    'product_variant_id' => $item->product_variant_id,
                    'product_name'       => (string) $item->product_name,
                    'variant_name'       => $item->variant_name,
                    'sku'                => $item->sku,
                    'unit'               => (string) ($item->unit ?: 'cái'),
                    'initial_qty'        => $qty,
                    'delivered_qty'      => 0,
                    'remaining_qty'      => $qty,
                    'status'             => CustomerStockStatus::InStock->value,
                    'stocked_at'         => $now,
                    'created_by'         => $userId,
                    'updated_by'         => $userId,
                ]);

                CustomerStockMovement::query()->create([
                    'customer_stock_id' => $stock->id,
                    'type'              => CustomerStockMovementType::StockIn->value,
                    'qty_delta'         => $qty,
                    'balance_after'     => $qty,
                    'reference_type'    => 'order',
                    'reference_id'      => $order->id,
                    'note'              => "Nhập kho ký gửi tự động từ đơn {$order->order_code}",
                    'created_by'        => $userId,
                    'created_at'        => $now,
                ]);

                $ingested[] = $stock;
            }

            return $ingested;
        });
    }
}
