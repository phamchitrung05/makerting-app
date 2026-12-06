<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Core\Services\AccountRateLimiter;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\DTOs\OutboundMessageDto;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Models\InboxMessage;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job đẩy tin nhắn trả lời ra nền tảng ngoài (Facebook,
 * Zalo OA, Web Widget) kèm điều tốc theo kênh qua `AccountRateLimiter`.
 * =====================================================================
 */
class SendOutboundMessageJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 60;

    public function __construct(
        public readonly int $messageId,
        public readonly array $buttons = [],
        public readonly array $platformOptions = [],
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.queues.outbound', 'inbox-outbound'));
    }

    public function handle(
        InboxDriverManager $drivers,
        AccountRateLimiter $rateLimiter,
    ): void {
        /** @var ?InboxMessage $message */
        $message = InboxMessage::query()
            ->with(['conversation.channel.oauthApp', 'conversation.contact'])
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
            $outbound = new OutboundMessageDto(
                recipientExternalId: $contact->external_user_id,
                messageType: (string) $message->message_type,
                text: $message->content,
                attachments: is_array($message->attachments_json) ? $message->attachments_json : [],
                buttons: $this->buttons,
                platformOptions: $this->platformOptions,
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
        } catch (Throwable $e) {
            $message->forceFill([
                'delivery_status' => MessageDeliveryStatus::Failed->value,
                'error_message'   => $e->getMessage(),
            ])->save();
        }
    }
}
