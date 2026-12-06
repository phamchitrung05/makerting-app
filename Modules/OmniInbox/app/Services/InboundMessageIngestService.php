<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\OmniInbox\Drivers\FacebookMessengerDriver;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa lưu tin nhắn đến từ mọi nền tảng vào DB.
 * =====================================================================
 *
 * Bảo đảm:
 * - Chống trùng tin nhắn theo `(conversation_id, external_message_id)` khi
 *   nền tảng gửi retry webhook.
 * - Tự upsert `InboxContact` và `InboxConversation`.
 * - Mở lại hội thoại nếu trước đó đã đánh dấu `resolved`.
 * - Bổ sung tên/avatar khách hàng (nếu driver hỗ trợ) mà không giữ lock DB.
 * =====================================================================
 */
class InboundMessageIngestService
{
    public function __construct(
        protected readonly InboxDriverManager $drivers,
    ) {}

    public function ingest(InboxChannel $channel, InboundMessageDto $dto): ?InboxMessage
    {
        $result = DB::transaction(function () use ($channel, $dto): array {
            $now = $dto->sentAt ?? now();

            /** @var InboxContact $contact */
            $contact = InboxContact::query()->firstOrCreate(
                [
                    'inbox_channel_id' => $channel->id,
                    'external_user_id' => $dto->externalUserId,
                ],
                [
                    'platform'     => $channel->platform,
                    'display_name' => $dto->senderDisplayName ?: ('Khách ' . Str::substr($dto->externalUserId, -6)),
                    'avatar_url'   => $dto->senderAvatarUrl,
                    'last_seen_at' => $now,
                ],
            );

            $contactUpdates = ['last_seen_at' => $now];
            if ($dto->senderDisplayName && (! $contact->display_name || str_starts_with($contact->display_name, 'Khách '))) {
                $contactUpdates['display_name'] = $dto->senderDisplayName;
            }
            if ($dto->senderAvatarUrl && ! $contact->avatar_url) {
                $contactUpdates['avatar_url'] = $dto->senderAvatarUrl;
            }
            $contact->forceFill($contactUpdates)->save();

            /** @var InboxConversation $conversation */
            $conversation = InboxConversation::query()->firstOrCreate(
                [
                    'inbox_channel_id' => $channel->id,
                    'inbox_contact_id' => $contact->id,
                ],
                [
                    'status'               => ConversationStatus::Open->value,
                    'ai_mode'              => app(OmniInboxConfigService::class)->defaultAiMode($channel),
                    'writing_profile_id'   => $channel->default_writing_profile_id,
                    'visual_style_id'      => $channel->default_visual_style_id,
                    'unread_count'         => 0,
                    'outcome'              => ConversationOutcome::Unknown->value,
                ],
            );

            // Chống trùng webhook retry theo external_message_id.
            if ($dto->externalMessageId !== null && $dto->externalMessageId !== '') {
                $exists = InboxMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('external_message_id', $dto->externalMessageId)
                    ->exists();

                if ($exists) {
                    return ['message' => null, 'contact' => $contact, 'conversation' => $conversation];
                }
            }

            /** @var InboxMessage $message */
            $message = InboxMessage::query()->create([
                'conversation_id'       => $conversation->id,
                'direction'             => MessageDirection::Inbound->value,
                'sender_type'           => MessageSenderType::Customer->value,
                'external_message_id'   => $dto->externalMessageId,
                'message_type'          => $dto->messageType,
                'content'               => $dto->content,
                'attachments_json'      => $dto->attachments !== [] ? $dto->attachments : null,
                'delivery_status'       => MessageDeliveryStatus::Delivered->value,
                'platform_payload_json' => $dto->rawPayload !== [] ? $dto->rawPayload : null,
                'sent_at'               => $now,
            ]);

            $preview = $this->buildPreview($dto);
            $mergedContext = $dto->context !== []
                ? array_merge($conversation->context_json ?? [], $dto->context)
                : $conversation->context_json;

            $conversation->forceFill([
                'status'                   => $conversation->status === ConversationStatus::Resolved->value
                    ? ConversationStatus::Open->value
                    : $conversation->status,
                'unread_count'             => ((int) $conversation->unread_count) + 1,
                'debounce_token'           => Str::random(24),
                'last_message_preview'     => $preview,
                'last_message_at'          => $now,
                'last_customer_message_at' => $now,
                'context_json'             => $mergedContext,
            ])->save();

            $channel->forceFill(['last_webhook_at' => now()])->save();

            return ['message' => $message, 'contact' => $contact, 'conversation' => $conversation];
        });

        /** @var ?InboxMessage $message */
        $message = $result['message'];
        if ($message === null) {
            return null;
        }

        /** @var InboxContact $contact */
        $contact = $result['contact'];
        /** @var InboxConversation $conversation */
        $conversation = $result['conversation'];

        $this->enrichContactProfileIfMissing($channel, $contact);

        InboundMessageReceived::dispatch($conversation, $message);

        return $message;
    }

    private function enrichContactProfileIfMissing(InboxChannel $channel, InboxContact $contact): void
    {
        if (! str_starts_with((string) $contact->display_name, 'Khách ') && $contact->avatar_url) {
            return;
        }

        $driver = $this->drivers->forChannel($channel);
        if (! $driver instanceof FacebookMessengerDriver) {
            return;
        }

        $profile = $driver->fetchSenderProfile($channel, $contact->external_user_id);
        if ($profile === null) {
            return;
        }

        $updates = [];
        if (! empty($profile['name'])) {
            $updates['display_name'] = $profile['name'];
        }
        if (! empty($profile['avatar_url'])) {
            $updates['avatar_url'] = $profile['avatar_url'];
        }
        if ($updates !== []) {
            $contact->forceFill($updates)->save();
        }
    }

    private function buildPreview(InboundMessageDto $dto): string
    {
        $text = trim((string) ($dto->content ?? ''));
        if ($text !== '') {
            return Str::limit($text, 280);
        }

        if ($dto->attachments !== []) {
            return '[Đã gửi tệp đính kèm]';
        }

        return '[Tin nhắn mới]';
    }
}
