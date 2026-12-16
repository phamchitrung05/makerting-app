<?php

namespace Modules\Payment\Services;

use Illuminate\Support\Facades\DB;
use Modules\Order\Contracts\PaymentLedgerGuardContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service đồng bộ tự động số tiền thực thu & trạng thái thanh toán lên `Order`.
 * =====================================================================
 *
 * Triển khai `PaymentLedgerGuardContract` để giữ kiến trúc phụ thuộc 1 chiều:
 * `Order` gọi qua contract mà không import trực tiếp `Modules/Payment`.
 *
 * Công thức đối soát chuẩn trên từng đơn hàng:
 * `net_paid = SUM(payment where status = confirmed) - SUM(refund where status = confirmed)`
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - hasPaymentsForOrder(int $orderId): kiểm tra đơn có giao dịch thu/hoàn chưa bị xóa mềm hay không.
 * - syncOrderPaymentSummary(Order $order): khóa ghi dòng `Order`, tính lại `paid_amount` & `payment_status`.
 * - syncOrderById(int $orderId): nạp theo ID và gọi `syncOrderPaymentSummary()`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Đơn hàng `Order` hoặc `$orderId`.
 * - OUTPUT: `Order` đã cập nhật `paid_amount` và `payment_status` khớp tuyệt đối sổ `payments`.
 * =====================================================================
 */
class PaymentSyncService implements PaymentLedgerGuardContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng đã phát sinh giao dịch nào trong bảng `payments` chưa.
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: bool (`true` nếu có ít nhất 1 giao dịch chưa soft-delete).
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function hasPaymentsForOrder(int $orderId): bool
    {
        return Payment::query()
            ->where('order_id', $orderId)
            ->exists();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính lại `paid_amount` và `payment_status` trên `Order` từ các phiếu đã xác nhận.
     * =====================================================================
     *
     * INPUT: Order $order.
     * OUTPUT: Order (bản ghi mới nhất sau cập nhật).
     * SIDE EFFECT: Khóa dòng `orders` (`lockForUpdate`), ghi lại `paid_amount` và `payment_status`.
     * =====================================================================
     */
    public function syncOrderPaymentSummary(Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            /** @var Order $lockedOrder */
            $lockedOrder = Order::withTrashed()->lockForUpdate()->findOrFail($order->id);

            $totals = Payment::query()
                ->where('order_id', $lockedOrder->id)
                ->where('status', PaymentStatus::Confirmed->value)
                ->selectRaw(
                    'SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END) as total_paid_in',
                    [PaymentTransactionType::Payment->value],
                )
                ->selectRaw(
                    'SUM(CASE WHEN transaction_type = ? THEN amount ELSE 0 END) as total_refund_out',
                    [PaymentTransactionType::Refund->value],
                )
                ->first();

            $totalIn = round((float) ($totals?->total_paid_in ?? 0), 2);
            $totalRefund = round((float) ($totals?->total_refund_out ?? 0), 2);
            $netPaid = round(max(0.0, $totalIn - $totalRefund), 2);
            $orderTotal = round(max(0.0, (float) $lockedOrder->total_amount), 2);

            if ($netPaid <= 0.0) {
                $nextStatus = $totalRefund > 0.0
                    ? OrderPaymentStatus::Refunded->value
                    : OrderPaymentStatus::Unpaid->value;
            } elseif ($netPaid >= $orderTotal) {
                $nextStatus = OrderPaymentStatus::Paid->value;
            } else {
                $nextStatus = OrderPaymentStatus::Partial->value;
            }

            $lockedOrder->update([
                'paid_amount'    => $netPaid,
                'payment_status' => $nextStatus,
            ]);

            return $lockedOrder->fresh();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm `Order` theo ID và thực hiện đồng bộ công nợ nếu đơn còn tồn tại.
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: ?Order.
     * SIDE EFFECT: Gọi `syncOrderPaymentSummary()` nếu tìm thấy đơn.
     * =====================================================================
     */
    public function syncOrderById(int $orderId): ?Order
    {
        $order = Order::withTrashed()->find($orderId);
        if (! $order) {
            return null;
        }

        return $this->syncOrderPaymentSummary($order);
    }
}
