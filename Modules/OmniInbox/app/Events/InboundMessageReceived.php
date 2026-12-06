<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * CHỨC NĂNG: Sự kiện phát ra khi hệ thống vừa tiếp nhận và lưu xong một tin nhắn đến.
 */
class InboundMessageReceived
{
    use Dispatchable, SerializesModels;

    public function __construct(
        public readonly InboxConversation $conversation,
        public readonly InboxMessage $message,
    ) {}
}
