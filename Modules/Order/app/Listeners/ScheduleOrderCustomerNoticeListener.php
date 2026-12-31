<?php

namespace Modules\Order\Listeners;

use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Events\OrderCompleted;
use Modules\Order\Events\OrderDelivered;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeScheduler;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Listener lắng nghe sự kiện `OrderCompleted` và `OrderDelivered`
 * để lên lịch tin thông báo đơn hàng chờ nhân viên duyệt gửi cho khách.
 * =====================================================================
 *
 * Bọc `try/catch` và gọi `report()` để lỗi lên lịch tin không bao giờ làm hỏng
 * luồng chuyển trạng thái đơn hàng hoặc phiếu giao hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): tiêm `OrderCustomerNoticeScheduler`.
 * - handleCompleted(): lên lịch tin `completed` khi đơn làm xong.
 * - handleDelivered(): lên lịch tin `delivered` khi đơn đã giao.
 * =====================================================================
 */
class ScheduleOrderCustomerNoticeListener
{
    /** CHỨC NĂNG: Tiêm `OrderCustomerNoticeScheduler`. */
    public function __construct(
        private readonly OrderCustomerNoticeScheduler $scheduler,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lên lịch tin thông báo "Đơn làm xong" khi nhận `OrderCompleted`.
     * =====================================================================
     *
     * INPUT: OrderCompleted $event.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `OrderCustomerNoticeScheduler::schedule`; nếu lỗi chỉ `report()`.
     * =====================================================================
     */
    public function handleCompleted(OrderCompleted $event): void
    {
        try {
            $this->scheduler->schedule($event->orderId, OrderNoticeType::Completed);
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lên lịch tin thông báo "Đơn đã giao" khi nhận `OrderDelivered`.
     * =====================================================================
     *
     * INPUT: OrderDelivered $event.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `OrderCustomerNoticeScheduler::schedule`; nếu lỗi chỉ `report()`.
     * =====================================================================
     */
    public function handleDelivered(OrderDelivered $event): void
    {
        try {
            $this->scheduler->schedule($event->orderId, OrderNoticeType::Delivered);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
