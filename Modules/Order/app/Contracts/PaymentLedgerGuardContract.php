<?php

namespace Modules\Order\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract bảo vệ đồng bộ công nợ từ sổ giao dịch thanh toán (`Payment`).
 * =====================================================================
 *
 * Giúp `Modules/Order` (Tầng 2) không phụ thuộc ngược vào `Modules/Payment`
 * (Tầng 3). Khi `Order` có giao dịch trong sổ thu chi, `OrderService` có thể
 * kiểm tra & tái đồng bộ `paid_amount` + `payment_status` từ `Payment` sau khi
 * thay đổi tổng tiền đơn hàng (`discount_amount`, `shipping_fee`, `items`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - hasPaymentsForOrder(int $orderId): kiểm tra đơn đã phát sinh phiếu thu/chi chưa.
 * - syncOrderPaymentSummary(Order $order): đồng bộ lại `paid_amount` & `payment_status`.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : ID đơn hàng hoặc instance `Order`.
 * - OUTPUT: Trạng thái sử dụng sổ thanh toán và kết quả đồng bộ công nợ.
 * =====================================================================
 */
interface PaymentLedgerGuardContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng đã có bản ghi thu/hoàn tiền nào chưa (không tính bản ghi đã xóa).
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: bool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function hasPaymentsForOrder(int $orderId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính lại `paid_amount` và `payment_status` cho `Order` theo sổ thanh toán.
     * =====================================================================
     *
     * INPUT: Order $order.
     * OUTPUT: Order (đã cập nhật và làm mới dữ liệu).
     * SIDE EFFECT: Cập nhật `orders.paid_amount` và `orders.payment_status`.
     * =====================================================================
     */
    public function syncOrderPaymentSummary(Order $order): Order;

    /**
     * CHỨC NĂNG: Nạp batch tóm tắt thanh toán từ sổ `payments` theo danh sách `order_id`.
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, array{has_payments: bool, net_paid: float, total_refund: float}>
     */
    public function paymentSummariesByOrderIds(array $orderIds): array;

    /**
     * CHỨC NĂNG: Áp bộ lọc `payment_status` đọc trực tiếp từ module Payment (fallback `orders` nếu chưa có phiếu thu).
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function applyPaymentStatusFilter(Builder $query, string $paymentStatus): Builder;
}
