<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Domain Event phát ra khi AI Agent chuyển giao hội thoại
 * sang nhân viên trực tiếp qua `omni_inbox.escalate_to_staff`.
 * =====================================================================
 *
 * Mang thông tin hội thoại, lý do escalate và mức độ ưu tiên để các
 * listener/hệ thống cảnh báo xử lý tiếp.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): đóng gói dữ liệu hội thoại cần chuyển giao.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxConversation $conversation`, `string $reason`, `?string $priority`.
 * - OUTPUT: Event object bất biến phát qua Event Dispatcher của Laravel.
 * =====================================================================
 */
class ConversationEscalated
{
    use Dispatchable, SerializesModels;

    /**
     * CHỨC NĂNG: Khởi tạo event chuyển giao hội thoại cho nhân viên.
     * INPUT: InboxConversation $conversation, string $reason, ?string $priority ('normal'|'high'|'urgent').
     * OUTPUT: instance ConversationEscalated.
     */
    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly string $reason,
        public readonly ?string $priority = 'normal',
    ) {}
}
