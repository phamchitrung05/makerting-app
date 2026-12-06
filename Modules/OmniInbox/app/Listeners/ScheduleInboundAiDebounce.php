<?php

namespace Modules\OmniInbox\Listeners;

use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Listener lắng nghe sự kiện `InboundMessageReceived` để
 * đẩy `ProcessInboundDebounceJob` với delay cấu hình (mặc định 4 giây).
 * =====================================================================
 *
 * Chỉ lập lịch khi kênh đang `active`, hội thoại không ở chế độ `human_takeover`,
 * không đang trong thời gian tạm dừng AI (`ai_paused_until`) và có `debounce_token`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(OmniInboxConfigService $config): inject cấu hình debounce theo kênh.
 * - handle(InboundMessageReceived $event): kiểm tra điều kiện và dispatch job có độ trễ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboundMessageReceived $event`.
 * - OUTPUT: void; side effect: dispatch `ProcessInboundDebounceJob` với delay.
 * =====================================================================
 */
class ScheduleInboundAiDebounce
{
    /**
     * CHỨC NĂNG: Khởi tạo listener với service đọc cấu hình 3 tầng OmniInbox.
     * INPUT: OmniInboxConfigService $config. OUTPUT: instance listener.
     */
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra điều kiện AI và lập lịch chạy debounce sau N giây.
     * =====================================================================
     *
     * INPUT:
     * - $event: InboundMessageReceived chứa `$conversation` và `$message`.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Dispatch `ProcessInboundDebounceJob($conversation->id, $token)` kèm delay.
     * =====================================================================
     */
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
