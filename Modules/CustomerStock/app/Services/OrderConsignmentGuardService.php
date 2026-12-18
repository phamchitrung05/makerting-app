<?php

namespace Modules\CustomerStock\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Models\CustomerStockMovement;
use Modules\Order\Contracts\ConsignmentStockGuardContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thực thi `ConsignmentStockGuardContract` cho module `Order`.
 * =====================================================================
 *
 * Được bind vào container ở `CustomerStockServiceProvider::register()` để `OrderService`
 * kiểm tra đơn ký gửi đã nhập kho hoặc đã phát sinh xuất kho chưa mà vẫn giữ phụ thuộc
 * một chiều từ `CustomerStock` xuống `Order`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - hasStockForOrder(int $orderId): kiểm tra đơn còn lô ký gửi chưa hủy.
 * - hasDispatchedStockForOrder(int $orderId): kiểm tra đơn đã xuất ít nhất 1 sản phẩm (`delivered_qty > 0`).
 * - revokeStockForCancelledOrder(int $orderId, ?int $userId): thu hồi toàn bộ tồn chưa xuất khi hủy đơn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ID đơn hàng `$orderId`.
 * - OUTPUT: Cờ bảo vệ toàn vẹn hoặc thu hồi tồn kho + ghi sổ cái.
 * =====================================================================
 */
class OrderConsignmentGuardService implements ConsignmentStockGuardContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng đã có bản ghi kho ký gửi còn hiệu lực hay chưa.
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: bool.
     * SIDE EFFECT: Chỉ đọc bảng `customer_stocks`.
     * =====================================================================
     */
    public function hasStockForOrder(int $orderId): bool
    {
        return CustomerStock::query()
            ->where('order_id', $orderId)
            ->where('status', '!=', CustomerStockStatus::Cancelled->value)
            ->exists();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng đã có lô ký gửi phát sinh xuất kho cho khách chưa.
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: bool (`true` nếu tồn tại bản ghi có `delivered_qty > 0`).
     * SIDE EFFECT: Chỉ đọc bảng `customer_stocks`.
     * =====================================================================
     */
    public function hasDispatchedStockForOrder(int $orderId): bool
    {
        return CustomerStock::query()
            ->where('order_id', $orderId)
            ->where('status', '!=', CustomerStockStatus::Cancelled->value)
            ->where('delivered_qty', '>', 0)
            ->exists();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn ký gửi vẫn còn tồn chưa xuất giao (`remaining_qty > 0`).
     * =====================================================================
     */
    public function hasRemainingStockForOrder(int $orderId): bool
    {
        return CustomerStock::query()
            ->where('order_id', $orderId)
            ->where('status', '!=', CustomerStockStatus::Cancelled->value)
            ->where('remaining_qty', '>', 0)
            ->exists();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thu hồi các lô kho ký gửi của đơn khi đơn bị hủy/xóa trước lúc xuất kho.
     * =====================================================================
     *
     * INPUT: int $orderId, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Đưa `remaining_qty` về `0`, `status = cancelled` và ghi movement `adjustment` âm.
     * EXCEPTION/TRANSACTION: Chạy trong `DB::transaction` với `lockForUpdate()`; ném `ValidationException`
     *                        nếu bất kỳ lô nào đã có `delivered_qty > 0`.
     * =====================================================================
     */
    public function revokeStockForCancelledOrder(int $orderId, ?int $userId = null): void
    {
        DB::transaction(function () use ($orderId, $userId): void {
            $stocks = CustomerStock::query()
                ->where('order_id', $orderId)
                ->where('status', '!=', CustomerStockStatus::Cancelled->value)
                ->lockForUpdate()
                ->get();

            $now = now();

            foreach ($stocks as $stock) {
                if ((int) $stock->delivered_qty > 0) {
                    throw ValidationException::withMessages([
                        'status' => ["Mặt hàng ký gửi {$stock->product_name} đã có đợt xuất giao cho khách, không thể thu hồi."],
                    ]);
                }

                $prevRemaining = (int) $stock->remaining_qty;
                $stock->update([
                    'remaining_qty' => 0,
                    'status'        => CustomerStockStatus::Cancelled->value,
                    'updated_by'    => $userId,
                ]);

                if ($prevRemaining > 0) {
                    CustomerStockMovement::query()->create([
                        'customer_stock_id' => $stock->id,
                        'type'              => CustomerStockMovementType::Adjustment->value,
                        'qty_delta'         => -$prevRemaining,
                        'balance_after'     => 0,
                        'reference_type'    => 'order_cancelled',
                        'reference_id'      => $orderId,
                        'note'              => "Thu hồi hàng ký gửi {$stock->product_name} do đơn hàng bị hủy/xóa trước lúc xuất kho",
                        'created_by'        => $userId,
                        'created_at'        => $now,
                    ]);
                }
            }
        });
    }
}
