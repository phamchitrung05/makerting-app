<?php

namespace Modules\Order\Contracts;

use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract thu tiền toàn bộ đơn hàng từ `Order` lên `Payment`.
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều: `Order` (Tầng 2) chỉ gọi interface này khi xác nhận
 * thu phần tiền còn lại trên Phiếu trạng thái đơn, còn `Payment` (Tầng 3)
 * chịu trách nhiệm triển khai tạo phiếu thu (`PaymentService::create`) và đồng bộ sổ cái.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collectFullPayment(Order $order, string $method, float $amount, ?int $userId = null): void.
 * =====================================================================
 */
interface OrderPaymentWorkflowContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo phiếu thu đã xác nhận cho số tiền còn lại của đơn hàng.
     * =====================================================================
     *
     * INPUT: Order $order, string $method, float $amount, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi bản ghi `payments` và đồng bộ `orders.paid_amount`.
     * =====================================================================
     */
    public function collectFullPayment(Order $order, string $method, float $amount, ?int $userId = null): void;
}
