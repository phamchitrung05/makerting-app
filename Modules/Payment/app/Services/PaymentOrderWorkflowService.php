<?php

namespace Modules\Payment\Services;

use Modules\Order\Contracts\OrderPaymentWorkflowContract;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `OrderPaymentWorkflowContract` trong module `Payment`.
 * =====================================================================
 *
 * Tiếp nhận yêu cầu thu toàn bộ công nợ còn lại từ `OrderWorkflowService`
 * và ủy quyền tạo phiếu thu `confirmed` cho `PaymentService`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collectFullPayment(int $orderId, ?int $customerId, string $method, float $amount, ?int $userId = null): void.
 * =====================================================================
 */
class PaymentOrderWorkflowService implements OrderPaymentWorkflowContract
{
    public function __construct(
        private readonly PaymentService $paymentService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo phiếu thu đã xác nhận cho số tiền còn lại của đơn hàng.
     * =====================================================================
     */
    public function collectFullPayment(int $orderId, ?int $customerId, string $method, float $amount, ?int $userId = null): void
    {
        $this->paymentService->create([
            'order_id'         => $orderId,
            'customer_id'      => $customerId,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => $method,
            'amount'           => $amount,
            'status'           => PaymentStatus::Confirmed->value,
            'note'             => 'Xác nhận đã thu toàn bộ từ phiếu trạng thái đơn hàng',
        ], $userId);
    }
}
