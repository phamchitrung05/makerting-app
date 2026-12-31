<?php

namespace Modules\Order\Listeners;

use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Order\Events\OrderConfirmed;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Listener đóng phiên AI Workflow tư vấn khi đơn nháp được xác nhận.
 * =====================================================================
 *
 * Lắng nghe đồng bộ `OrderConfirmed`, gọi `WorkflowDispatcherContract` của `Core`
 * để hủy các phiên đang chạy theo `inbox_conversation` (nếu có) và `order_draft`
 * mà không nhắn thêm cho khách và không đụng phiên `order_unpaid`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): điều phối hủy hai loại phiên workflow độc lập nhau.
 * - cancelSafely(): thực thi `cancelActiveRuns` có bọc `try/catch` để không làm lỗi xác nhận đơn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Domain Event `OrderConfirmed`.
 * - OUTPUT: Không trả về; gọi hủy phiên chạy AI Workflow và ghi nhận lỗi qua `report()` nếu có.
 * =====================================================================
 */
class CloseConsultingSessionOnOrderConfirmedListener
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Hủy phiên tư vấn đoạn chat và phiên nhắc đơn nháp khi đơn được xác nhận.
     * =====================================================================
     *
     * INPUT: OrderConfirmed $event.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `WorkflowDispatcherContract::cancelActiveRuns` cho `inbox_conversation` (nếu có)
     *              và `order_draft`. Không ném ngoại lệ ra ngoài nếu việc hủy phiên gặp lỗi.
     * =====================================================================
     */
    public function handle(OrderConfirmed $event): void
    {
        if (! app()->bound(WorkflowDispatcherContract::class)) {
            return;
        }

        /** @var WorkflowDispatcherContract $dispatcher */
        $dispatcher = app(WorkflowDispatcherContract::class);
        $reason = sprintf('Đơn #%s đã được xác nhận, đóng phiên tư vấn.', $event->orderCode);

        if ($event->conversationId !== null && $event->conversationId > 0) {
            $this->cancelSafely($dispatcher, 'inbox_conversation', $event->conversationId, $reason);
        }

        $this->cancelSafely($dispatcher, 'order_draft', $event->orderId, $reason);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gọi hủy phiên workflow độc lập và ghi nhận lỗi mà không làm gián đoạn luồng chính.
     * =====================================================================
     *
     * INPUT:
     * - $dispatcher (WorkflowDispatcherContract): dịch vụ điều phối workflow đã bind từ Core.
     * - $correlationType (string): loại ngữ cảnh phiên (`inbox_conversation` | `order_draft`).
     * - $correlationId (int): ID đối tượng gắn với phiên workflow.
     * - $reason (string): lý do hủy phiên tiếng Việt có mã đơn.
     *
     * OUTPUT: void.
     * SIDE EFFECT: Hủy phiên workflow đang chạy; nếu phát sinh `Throwable` thì gọi `report($e)`.
     * =====================================================================
     */
    private function cancelSafely(
        WorkflowDispatcherContract $dispatcher,
        string $correlationType,
        int $correlationId,
        string $reason,
    ): void {
        try {
            $dispatcher->cancelActiveRuns($correlationType, $correlationId, $reason);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
