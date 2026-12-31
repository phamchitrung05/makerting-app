<?php

namespace Modules\Order\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra khi đơn nháp (`draft`) được xác nhận.
 * =====================================================================
 *
 * Được phát sau khi `OrderService` chuyển thành công một đơn hàng từ trạng thái
 * `draft` sang `pending`, `processing` hoặc `completed`. Implements
 * `ShouldDispatchAfterCommit` để chỉ phát khi giao dịch DB bao ngoài đã commit.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói dữ liệu định danh bất biến của đơn hàng vừa xác nhận.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các thuộc tính scalar của `Order` (`orderId`, `orderCode`, `conversationId`, `status`, `triggeredByUserId`).
 * - OUTPUT: Payload event bất biến phát qua Laravel Event Dispatcher sau commit.
 * =====================================================================
 */
class OrderConfirmed implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo payload Domain Event cho đơn nháp vừa được xác nhận.
     * =====================================================================
     *
     * INPUT:
     * - $orderId (int): ID đơn hàng vừa xác nhận.
     * - $orderCode (string): mã đơn hàng (`ODR-...`).
     * - $conversationId (?int): ID đoạn chat nguồn gắn với đơn (nếu có).
     * - $status (string): trạng thái mới sau xác nhận (`pending` | `processing` | `completed`).
     * - $triggeredByUserId (?int): ID nhân viên thực hiện chuyển trạng thái.
     *
     * OUTPUT: Instance `OrderConfirmed`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderCode,
        public readonly ?int $conversationId,
        public readonly string $status,
        public readonly ?int $triggeredByUserId = null,
    ) {}
}
