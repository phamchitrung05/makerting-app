<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Services\AccountRateLimiter;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Models\InboxMessage;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job đẩy tin nhắn trả lời ra nền tảng ngoài (Facebook,
 * Zalo OA, Web Widget) kèm điều tốc theo kênh qua `AccountRateLimiter`.
 * =====================================================================
 *
 * Được dispatch sau khi nhân viên gửi tin, duyệt nháp AI hoặc AI chạy chế độ
 * `ai_auto`. Bảo đảm chống gửi trùng tin đã `sent`, tự release khi vượt
 * rate limit phút và ghi nhận trạng thái lỗi vào `inbox_messages`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(int $messageId, array $buttons, array $platformOptions): gán queue `inbox-outbound`.
 * - handle(InboxDriverManager $drivers, AccountRateLimiter $rateLimiter): gửi tin qua driver.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$messageId` của `InboxMessage`, tùy chọn `$buttons` và `$platformOptions`.
 * - OUTPUT: void; side effect: gọi API nền tảng, UPDATE `inbox_messages`, dispatch `OutboundMessageSent`.
 * =====================================================================
 */
class SendOutboundMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    /**
     * CHỨC NĂNG: Khởi tạo job gửi tin nhắn ra ngoài, chạy sau commit trên queue `inbox-outbound`.
     * INPUT: int $messageId, array $buttons, array $platformOptions.
     * OUTPUT: instance job.
     */
    public function __construct(
        public readonly int $messageId,
        public readonly array $buttons = [],
        public readonly array $platformOptions = [],
        public readonly bool $sendTypingBefore = false,
        public readonly bool $sendTypingAfter = false,
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.queues.outbound', 'inbox-outbound'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải tin nhắn, kiểm tra rate limit và gọi Driver gửi ra nền tảng.
     * =====================================================================
     *
     * INPUT:
     * - $drivers: InboxDriverManager phân giải driver theo kênh.
     * - $rateLimiter: AccountRateLimiter kiểm tra giới hạn tốc độ gửi/phút.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Gọi HTTP ra nền tảng ngoài, UPDATE `delivery_status`, `external_message_id` hoặc `error_message`
     *   trên `inbox_messages`, dispatch `OutboundMessageSent` khi thành công.
     *
     * EXCEPTION/TRANSACTION:
     * - Bắt `Throwable` để cập nhật `delivery_status = failed` và rethrow khi vẫn còn lượt retry.
     * =====================================================================
     */
    public function handle(
        InboxDriverManager $drivers,
        AccountRateLimiter $rateLimiter,
    ): void {
        /** @var ?InboxMessage $message */
        $message = InboxMessage::query()
            ->with(['conversation.channel.oauthApp', 'conversation.contact', 'replyToMessage'])
            ->find($this->messageId);

        if ($message === null || $message->delivery_status === MessageDeliveryStatus::Sent->value) {
            return;
        }

        $conversation = $message->conversation;
        $channel = $conversation?->channel;
        $contact = $conversation?->contact;

        if ($conversation === null || $channel === null || $contact === null) {
            $message->forceFill([
                'delivery_status' => MessageDeliveryStatus::Failed->value,
                'error_message'   => 'Thiếu thông tin kênh hoặc người nhận cho tin nhắn.',
            ])->save();

            if ($conversation !== null) {
                ConversationUpdated::dispatch($conversation, $message, 'outbound_failed');
            }

            return;
        }

        $maxPerMin = app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->rateLimitPerMin();
        if (! $rateLimiter->allowed((string) $channel->platform, $channel->id, $maxPerMin)) {
            $this->release(max(2, $rateLimiter->retryAfter((string) $channel->platform, $channel->id, $maxPerMin)));

            return;
        }

        try {
            $rateLimiter->hit((string) $channel->platform, $channel->id, 60);

            $driver = $drivers->forChannel($channel);
            if ($this->sendTypingBefore && $driver instanceof TypingIndicatorDriverContract) {
                try {
                    $driver->sendTypingIndicator($channel, $conversation, 'typing_on');
                } catch (Throwable) {
                    // Best-effort: lỗi typing không được chặn tin chính.
                }
            }

            $platformOptions = $this->platformOptions;
            if (empty($platformOptions['mentions']) && is_array($message->platform_payload_json['mentions'] ?? null)) {
                $platformOptions['mentions'] = $message->platform_payload_json['mentions'];
            }
            if (empty($platformOptions['quote']) && $message->replyToMessage !== null) {
                $quoteTarget = $message->replyToMessage;
                $quotePayload = is_array($quoteTarget->platform_payload_json) ? $quoteTarget->platform_payload_json : [];
                $platformOptions['quote'] = array_filter([
                    'message_id'          => (int) $quoteTarget->id,
                    'external_message_id' => $quoteTarget->external_message_id,
                    'content'             => $quoteTarget->content,
                    'message_type'        => $quoteTarget->message_type,
                    'quote_meta'          => is_array($quotePayload['quote_meta'] ?? null) ? $quotePayload['quote_meta'] : null,
                ], static fn ($v): bool => $v !== null);
            }

            $outbound = new OutboundMessageDto(
                recipientExternalId: $contact->external_user_id,
                messageType: (string) $message->message_type,
                text: $message->content,
                attachments: is_array($message->attachments_json) ? $message->attachments_json : [],
                buttons: $this->buttons,
                platformOptions: $platformOptions,
            );

            $result = $driver->send($channel, $conversation, $outbound);

            $message->forceFill([
                'external_message_id'   => $result['external_message_id'] ?? $message->external_message_id,
                'delivery_status'       => $result['delivery_status'] ?? MessageDeliveryStatus::Sent->value,
                'error_code'            => null,
                'error_message'         => null,
                'platform_payload_json' => $result['raw'] ?? null,
                'sent_at'               => $message->sent_at ?? now(),
            ])->save();

            OutboundMessageSent::dispatch($conversation, $message);

            if ($this->sendTypingAfter && $driver instanceof TypingIndicatorDriverContract) {
                try {
                    $driver->sendTypingIndicator($channel, $conversation, 'typing_on');
                } catch (Throwable) {
                    // Best-effort: hiển thị đang soạn tin trong lúc chờ bong bóng kế tiếp.
                }
            }
        } catch (Throwable $e) {
            $message->forceFill([
                'delivery_status' => MessageDeliveryStatus::Failed->value,
                'error_message'   => $e->getMessage(),
            ])->save();

            ConversationUpdated::dispatch($conversation, $message, 'outbound_failed');
        }
    }
}
