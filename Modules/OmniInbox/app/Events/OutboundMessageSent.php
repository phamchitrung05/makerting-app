<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra sau khi `SendOutboundMessageJob`
 * gửi thành công tin nhắn trả lời ra nền tảng ngoài.
 * =====================================================================
 *
 * Cho phép mở rộng các listener đồng bộ realtime, thống kê hoặc log audit
 * mà không làm phình code job gửi tin.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói hội thoại và bản ghi tin nhắn đã gửi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation $conversation`, `InboxMessage $message`.
 * - OUTPUT: Event object phát qua Laravel Event Dispatcher.
 * =====================================================================
 */
class OutboundMessageSent
{
    use Dispatchable, SerializesModels;

    /**
     * CHỨC NĂNG: Khởi tạo event xác nhận đã gửi tin nhắn ra nền tảng ngoài.
     * INPUT: InboxConversation $conversation, InboxMessage $message.
     * OUTPUT: instance OutboundMessageSent.
     */
    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly InboxMessage $message,
    ) {}
}
