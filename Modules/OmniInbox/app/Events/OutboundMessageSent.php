<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * CHỨC NĂNG: Sự kiện phát ra sau khi gửi tin nhắn thành công ra nền tảng ngoài.
 */
class OutboundMessageSent
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly InboxMessage $message,
    ) {}
}
