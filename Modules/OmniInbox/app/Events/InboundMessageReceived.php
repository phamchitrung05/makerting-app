<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra ngay sau khi tiếp nhận và lưu
 * thành công một tin nhắn đến mới trong `InboundMessageIngestService`.
 * =====================================================================
 *
 * Listener `ScheduleInboundAiDebounce` lắng nghe sự kiện này để lập lịch
 * gom tin nhắn (debounce) trước khi gọi AI Agent trả lời hoặc tạo nháp.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói hội thoại và tin nhắn vừa lưu.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation $conversation`, `InboxMessage $message`.
 * - OUTPUT: Event object phát qua Laravel Event Dispatcher.
 * =====================================================================
 */
class InboundMessageReceived
{
    use Dispatchable, SerializesModels;

    /**
     * CHỨC NĂNG: Khởi tạo event sau khi lưu xong tin nhắn đến.
     * INPUT: InboxConversation $conversation, InboxMessage $message.
     * OUTPUT: instance InboundMessageReceived.
     */
    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly InboxMessage $message,
    ) {}
}
