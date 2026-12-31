<?php

namespace Modules\Order\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra khi đơn hàng lấy 1 lần đã được giao (`delivered`).
 * =====================================================================
 *
 * Được phát từ `ShippingGuardService::applyStatusTransition()` khi phiếu giao
 * loại `direct_order` gắn với `order_id` chuyển từ trạng thái khác sang `delivered`.
 * Implements `ShouldDispatchAfterCommit` để chỉ phát sau khi giao dịch DB đã commit.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): đóng gói ID đơn hàng vừa giao và ID người thực hiện.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `orderId` (int) và `triggeredByUserId` (?int).
 * - OUTPUT: Payload event bất biến phát qua Laravel Event Dispatcher sau commit.
 * =====================================================================
 */
class OrderDelivered implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo payload Domain Event cho đơn hàng vừa giao thành công.
     * =====================================================================
     *
     * INPUT:
     * - $orderId (int): ID đơn hàng được giao.
     * - $triggeredByUserId (?int): ID nhân viên thực hiện chuyển trạng thái giao.
     *
     * OUTPUT: Instance `OrderDelivered`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        public readonly int $orderId,
        public readonly ?int $triggeredByUserId = null,
    ) {}
}
