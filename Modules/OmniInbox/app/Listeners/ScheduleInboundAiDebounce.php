<?php

namespace Modules\OmniInbox\Listeners;

use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageType;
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

        // Cô lập Phòng Train AI & Phòng Điều hành Center Agent khỏi luồng trả lời khách thông thường.
        if ($conversation->isInternalAssistantRoom()) {
            return;
        }

        if ($channel === null || $channel->status !== ChannelStatus::Active->value) {
            return;
        }

        $token = (string) ($conversation->debounce_token ?? '');
        if ($token === '') {
            return;
        }

        $isGroup = $conversation->thread_type === 'group';
        $channelAllowsReply = $this->config->shouldGroupAiReply($channel, $conversation, $event->message);
        if (! $channelAllowsReply && $isGroup && $this->config->hasPendingOwnerSummon($channel, $conversation)) {
            $channelAllowsReply = true;
        }

        // Phương án A: ngay cả khi đang ở `human_takeover`, tạm dừng AI (`ai_paused_until`),
        // hoặc Nhóm đang tắt trả lời / chờ @mention / ngoài khung giờ, vẫn chạy ngầm `analysisOnly: true`
        // để cập nhật Tóm tắt + Bộ sườn 3 chặng + Đề xuất hành động mà tuyệt đối không gửi tin.
        $analysisOnly = $conversation->ai_mode === ConversationAiMode::HumanTakeover->value
            || ($conversation->ai_paused_until !== null && $conversation->ai_paused_until->isFuture())
            || ! $channelAllowsReply;

        $delaySeconds = ($isGroup && ! $analysisOnly)
            ? max($this->config->groupGraceSeconds($channel), $this->config->debounceSeconds($channel))
            : $this->config->debounceSeconds($channel);

        // Nếu khách gửi ảnh không kèm chữ, đảm bảo chờ tối thiểu theo cài đặt (mặc định 12s) để khách kịp gõ giải thích phía sau.
        $imageMinDebounce = $this->config->imageOnlyMinDebounceSeconds();
        $isCaptionlessImage = $event->message->message_type === MessageType::Image->value
            && trim((string) ($event->message->content ?? '')) === '';
        if (! $analysisOnly && $isCaptionlessImage && $imageMinDebounce > 0) {
            $delaySeconds = max($delaySeconds, $imageMinDebounce);
        }

        ProcessInboundDebounceJob::dispatch($conversation->id, $token, $analysisOnly)
            ->delay(now()->addSeconds($delaySeconds));
    }
}
