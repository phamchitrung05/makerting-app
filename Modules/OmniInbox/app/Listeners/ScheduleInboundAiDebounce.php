<?php

namespace Modules\OmniInbox\Listeners;

use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lắng nghe tin nhắn đến (`InboundMessageReceived`) để
 * đẩy `ProcessInboundDebounceJob` với delay cấu hình (mặc định 4 giây).
 * =====================================================================
 */
class ScheduleInboundAiDebounce
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    public function handle(InboundMessageReceived $event): void
    {
        $conversation = $event->conversation->loadMissing('channel');
        $channel = $conversation->channel;

        if ($channel === null || $channel->status !== ChannelStatus::Active->value) {
            return;
        }

        if ($conversation->ai_mode === ConversationAiMode::HumanTakeover->value) {
            return;
        }

        if ($conversation->ai_paused_until !== null && $conversation->ai_paused_until->isFuture()) {
            return;
        }

        $token = (string) ($conversation->debounce_token ?? '');
        if ($token === '') {
            return;
        }

        $delaySeconds = $this->config->debounceSeconds($channel);

        ProcessInboundDebounceJob::dispatch($conversation->id, $token)
            ->delay(now()->addSeconds($delaySeconds));
    }
}
