<?php

namespace Modules\Payment\Services;

use Illuminate\Database\Eloquent\Builder;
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
     * CHỨC NĂNG: Đồng bộ `paid_amount` và `payment_status` cho `Order` qua `$orderId` (tuân thủ Contract).
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `syncOrderById()`.
     * =====================================================================
     */
    public function syncOrderPaymentSummaryById(int $orderId): void
    {
        $this->syncOrderById($orderId);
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp batch tóm tắt thực thu/hoàn tiền từ bảng `payments` cho nhiều `order_id`.
     * =====================================================================
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array{has_payments: bool, net_paid: float, total_refund: float}>
     */
    public function paymentSummariesByOrderIds(array $orderIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        $rows = Payment::query()
            ->whereIn('order_id', $cleanIds)
            ->groupBy('order_id')
            ->selectRaw('order_id')
            ->selectRaw('COUNT(*) as total_rows')
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as confirmed_in',
                [PaymentStatus::Confirmed->value, PaymentTransactionType::Payment->value],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as confirmed_refund',
                [PaymentStatus::Confirmed->value, PaymentTransactionType::Refund->value],
            )
            ->get();

        $summaries = [];
        foreach ($rows as $row) {
            $totalIn = round((float) ($row->confirmed_in ?? 0), 2);
            $totalRefund = round((float) ($row->confirmed_refund ?? 0), 2);
            $summaries[(int) $row->order_id] = [
                'has_payments' => (int) ($row->total_rows ?? 0) > 0,
                'net_paid'     => round(max(0.0, $totalIn - $totalRefund), 2),
                'total_refund' => $totalRefund,
            ];
        }

        return $summaries;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Áp bộ lọc `payment_status` lên truy vấn `Order` đọc trực tiếp từ sổ `payments`.
     * =====================================================================
     */
    public function applyPaymentStatusFilter(Builder $query, string $paymentStatus): Builder
    {
        $clean = trim($paymentStatus);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        if (OrderPaymentStatus::tryFrom($clean) === null) {
            return $query->whereRaw('1 = 0');
        }

        $confirmed = PaymentStatus::Confirmed->value;
        $typePayment = PaymentTransactionType::Payment->value;
        $typeRefund = PaymentTransactionType::Refund->value;

        $confirmedInSql = "(SELECT COALESCE(SUM(p_in.amount), 0) FROM payments p_in WHERE p_in.order_id = orders.id AND p_in.deleted_at IS NULL AND p_in.status = '{$confirmed}' AND p_in.transaction_type = '{$typePayment}')";
        $confirmedRefundSql = "(SELECT COALESCE(SUM(p_ref.amount), 0) FROM payments p_ref WHERE p_ref.order_id = orders.id AND p_ref.deleted_at IS NULL AND p_ref.status = '{$confirmed}' AND p_ref.transaction_type = '{$typeRefund}')";
        $netPaidSql = "({$confirmedInSql} - {$confirmedRefundSql})";

        $hasPayments = static function ($sub): void {
            $sub->selectRaw('1')
                ->from('payments')
                ->whereColumn('payments.order_id', 'orders.id')
                ->whereNull('payments.deleted_at');
        };

        return $query->where(static function (Builder $outer) use ($clean, $hasPayments, $netPaidSql, $confirmedRefundSql): void {
            $outer->where(static function (Builder $fromPayments) use ($clean, $hasPayments, $netPaidSql, $confirmedRefundSql): void {
                $fromPayments->whereExists($hasPayments);

                match ($clean) {
                    OrderPaymentStatus::Paid->value => $fromPayments
                        ->whereRaw("{$netPaidSql} > 0")
                        ->whereRaw("{$netPaidSql} >= orders.total_amount"),
                    OrderPaymentStatus::Partial->value => $fromPayments
                        ->whereRaw("{$netPaidSql} > 0")
                        ->whereRaw("{$netPaidSql} < orders.total_amount"),
                    OrderPaymentStatus::Refunded->value => $fromPayments
                        ->whereRaw("{$netPaidSql} <= 0")
                        ->whereRaw("{$confirmedRefundSql} > 0"),
                    OrderPaymentStatus::Unpaid->value => $fromPayments
                        ->whereRaw("{$netPaidSql} <= 0")
                        ->whereRaw("{$confirmedRefundSql} <= 0"),
                    default => $fromPayments->whereRaw('1 = 0'),
                };
            })->orWhere(static function (Builder $fallbackOrder) use ($clean, $hasPayments): void {
                $fallbackOrder->whereNotExists($hasPayments)
                    ->where('orders.payment_status', $clean);
            });
        });
    }
}
