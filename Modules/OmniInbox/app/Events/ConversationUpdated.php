<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra khi hội thoại hoặc trạng thái tin
 * nhắn thay đổi (tạo nháp AI, tin gửi lỗi, nhân viên cập nhật/nhắn tin).
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation $conversation`, `?InboxMessage $message`, `string $reason`.
 * - OUTPUT: Event object bất biến phát qua Event Dispatcher của Laravel.
 * =====================================================================
 */
class ConversationUpdated
{
    use Dispatchable, SerializesModels;

    /**
     * CHỨC NĂNG: Khởi tạo event đồng bộ trạng thái hội thoại/tin nhắn real-time.
     * INPUT: InboxConversation $conversation, ?InboxMessage $message, string $reason.
     * OUTPUT: instance ConversationUpdated.
     */
    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly ?InboxMessage $message = null,
        public readonly string $reason = 'updated',
    ) {}
}
