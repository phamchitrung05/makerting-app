<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\OmniInbox\Models\InboxConversation;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải tín hiệu hội thoại đã có đơn hàng xác nhận
 * (`ConfirmedOrderSignalResolver`).
 * =====================================================================
 *
 * Hỏi `ConversationOrderSummaryContract` của `Core` một cách an toàn để
 * gắn cờ `has_confirmed_order` vào payload gửi sang `AiWorkflow` mà không
 * làm `AiWorkflow` phụ thuộc vào `Order`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - hasConfirmedOrder(InboxConversation $conversation): kiểm tra hội thoại
 *   khách hàng có đơn đã xác nhận gần đây hay không.
 * =====================================================================
 */
class ConfirmedOrderSignalResolver
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra cuộc hội thoại có đơn hàng đã xác nhận gần đây không.
     * =====================================================================
     * INPUT : InboxConversation $conversation — cuộc hội thoại cần kiểm tra.
     * OUTPUT: bool — `true` nếu là hội thoại khách hàng và có đơn đã xác nhận;
     *         `false` cho phòng Train AI, phòng điều hành, chưa bind contract hoặc lỗi.
     * SIDE EFFECT: Gọi truy vấn đọc qua `ConversationOrderSummaryContract`.
     * EXCEPTION/TRANSACTION: Bắt mọi `Throwable` và trả `false` an toàn.
     * =====================================================================
     */
    public function hasConfirmedOrder(InboxConversation $conversation): bool
    {
        if ($conversation->isTrainingRoom() || $conversation->isExecutiveRoom()) {
            return false;
        }

        if (! app()->bound(ConversationOrderSummaryContract::class)) {
            return false;
        }

        try {
            return app(ConversationOrderSummaryContract::class)
                ->hasRecentConfirmedOrder((int) $conversation->id);
        } catch (Throwable) {
            return false;
        }
    }
}
