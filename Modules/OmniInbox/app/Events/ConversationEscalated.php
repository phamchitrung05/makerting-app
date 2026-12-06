<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;

/**
 * CHỨC NĂNG: Event phát khi AI Agent gọi `omni_inbox.escalate_to_staff`
 * chuyển giao cuộc hội thoại cho nhân viên thật xử lý.
 */
class ConversationEscalated
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly string $reason,
        public readonly ?string $priority = 'normal',
    ) {}
}
