<?php

namespace Modules\Order\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract thu tiền toàn bộ đơn hàng từ `Order` lên `Payment`.
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều và không truyền Eloquent Model qua ranh giới Contract:
 * `Order` (Tầng 2) chỉ gửi `orderId`, `customerId`, `method`, `amount`; còn
 * `Payment` (Tầng 3) triển khai tạo phiếu thu (`PaymentService::create`) và đồng bộ sổ cái.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collectFullPayment(int $orderId, ?int $customerId, string $method, float $amount, ?int $userId = null): void.
 * =====================================================================
 */
interface OrderPaymentWorkflowContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo phiếu thu đã xác nhận cho số tiền còn lại của đơn hàng.
     * =====================================================================
     *
     * INPUT: int $orderId, ?int $customerId, string $method, float $amount, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi bản ghi `payments` và đồng bộ `orders.paid_amount`.
     * =====================================================================
     */
    public function collectFullPayment(int $orderId, ?int $customerId, string $method, float $amount, ?int $userId = null): void;
}
