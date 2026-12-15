<?php

namespace Modules\Order\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra khi một `Order` đạt trạng thái Hoàn thành.
 * =====================================================================
 *
 * Được phát sau khi `OrderService` lưu thành công giao dịch tạo hoặc cập nhật
 * đưa đơn hàng sang trạng thái `completed`, giúp các module tầng trên như
 * `CustomerStock` lắng nghe phản ứng một chiều mà không tạo phụ thuộc vòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói dữ liệu định danh bất biến của đơn hàng hoàn thành.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các thuộc tính scalar của `Order` (`orderId`, `orderCode`, `orderType`, `customerId`, `triggeredByUserId`).
 * - OUTPUT: Payload event bất biến phát qua Laravel Event Dispatcher.
 * =====================================================================
 */
class OrderCompleted
{
    use Dispatchable, SerializesModels;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo payload Domain Event cho đơn hàng vừa hoàn thành.
     * =====================================================================
     *
     * INPUT:
     * - $orderId (int): ID đơn hàng vừa hoàn thành.
     * - $orderCode (string): mã đơn hàng (`ORD-...`).
     * - $orderType (string): phân loại đơn (`one_time` | `consignment`).
     * - $customerId (?int): ID khách hàng liên kết (nếu có).
     * - $triggeredByUserId (?int): ID nhân viên thực hiện chuyển trạng thái.
     *
     * OUTPUT: Instance `OrderCompleted`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderCode,
        public readonly string $orderType,
        public readonly ?int $customerId,
        public readonly ?int $triggeredByUserId = null,
    ) {}
}
