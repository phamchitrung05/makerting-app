<?php

namespace Modules\Order\Services;

use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Events\OrderCompleted;
use Modules\Order\Events\OrderConfirmed;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối phát Domain Event theo bước chuyển trạng thái đơn hàng.
 * =====================================================================
 *
 * Tập trung toàn bộ quy tắc phát sự kiện trạng thái (`OrderConfirmed`, `OrderCompleted`)
 * tách khỏi `OrderService` để giữ facade gọn và đảm bảo thứ tự phát thống nhất.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - dispatchForTransition(): phát `OrderConfirmed` và/hoặc `OrderCompleted` theo trạng thái cũ → mới.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Instance `Order` đã lưu, trạng thái trước đó (`null` nếu vừa tạo) và ID người thao tác.
 * - OUTPUT: Không trả về; phát Domain Event tương ứng qua Laravel Event Dispatcher.
 * =====================================================================
 */
class OrderStatusEventDispatcher
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Phát các Domain Event phù hợp khi đơn hàng tạo mới hoặc đổi trạng thái.
     * =====================================================================
     *
     * INPUT:
     * - $order (Order): đơn hàng ở trạng thái sau khi lưu.
     * - $previousStatus (?string): trạng thái trước khi cập nhật (`null` nghĩa là đơn vừa tạo).
     * - $userId (?int): ID nhân viên thực hiện thao tác.
     *
     * OUTPUT: void.
     * SIDE EFFECT:
     * - Phát `OrderConfirmed` khi chuyển từ `draft` sang `pending`/`processing`/`completed`.
     * - Phát `OrderCompleted` khi trạng thái mới là `completed` và trước đó khác `completed`.
     * - Nếu `draft` → `completed`, phát `OrderConfirmed` trước `OrderCompleted`.
     * =====================================================================
     */
    public function dispatchForTransition(Order $order, ?string $previousStatus, ?int $userId = null): void
    {
        $currentStatus = (string) $order->status;

        $confirmedStatuses = [
            OrderStatus::Pending->value,
            OrderStatus::Processing->value,
            OrderStatus::Completed->value,
        ];

        if ($previousStatus === OrderStatus::Draft->value && in_array($currentStatus, $confirmedStatuses, true)) {
            OrderConfirmed::dispatch(
                (int) $order->id,
                (string) $order->order_code,
                $order->conversation_id ? (int) $order->conversation_id : null,
                $currentStatus,
                $userId,
            );
        }

        if ($currentStatus === OrderStatus::Completed->value && $previousStatus !== OrderStatus::Completed->value) {
            OrderCompleted::dispatch(
                (int) $order->id,
                (string) $order->order_code,
                (string) ($order->order_type ?: OrderType::OneTime->value),
                $order->customer_id ? (int) $order->customer_id : null,
                $userId,
            );
        }
    }
}
