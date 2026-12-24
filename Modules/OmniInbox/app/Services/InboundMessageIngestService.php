<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\OmniInbox\DTOs\InboundMessageDto;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Jobs\ProcessExecutiveZaloJob;
use Modules\OmniInbox\Jobs\ProcessInboundDebounceJob;
use Modules\OmniInbox\Jobs\ProcessTrainingCommandJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxContact;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Executive\ExecutiveZaloBridgeService;
use Modules\OmniInbox\Services\Training\TrainingRoomService;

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
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(InboxDriverManager $drivers): inject trình quản lý driver.
 * - ingest(InboxChannel $channel, InboundMessageDto $dto): lưu contact/conversation/message trong transaction,
 *   làm giàu profile và dispatch `InboundMessageReceived`.
 * - enrichContactProfileIfMissing(InboxChannel $channel, InboxContact $contact): lấy tên/avatar PSID từ Facebook nếu thiếu.
 * - buildPreview(InboundMessageDto $dto): rút gọn text/attachment thành chuỗi preview tối đa 280 ký tự.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel` và `InboundMessageDto`.
 * - OUTPUT: `?InboxMessage` vừa tạo (hoặc `null` nếu trùng `external_message_id`).
 * =====================================================================
 */
class InboundMessageIngestService
{
    /**
     * CHỨC NĂNG: Khởi tạo service nhập tin nhắn với InboxDriverManager.
     * INPUT: InboxDriverManager $drivers. OUTPUT: instance InboundMessageIngestService.
     */
    public function __construct(
        protected readonly InboxDriverManager $drivers,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lưu tin nhắn đến vào DB (có idempotency) và kích hoạt AI debounce.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel nhận webhook.
     * - $dto: InboundMessageDto đã được driver chuẩn hóa.
     *
     * OUTPUT:
     * - ?InboxMessage: bản ghi tin nhắn mới tạo, hoặc `null` nếu bị trùng `external_message_id`.
     *
     * SIDE EFFECT / TRANSACTION:
     * - Trong `DB::transaction()`: upsert `InboxContact` & `InboxConversation`, INSERT `InboxMessage`,
     *   tăng `unread_count`, sinh `debounce_token` mới, cập nhật `last_webhook_at`.
     * - Sau commit: gọi Graph API (nếu thiếu tên/avatar) và dispatch `InboundMessageReceived`.
     * =====================================================================
     */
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

            $contactUpdates = [];
            if (! $dto->isEcho) {
                $contactUpdates['last_seen_at'] = $now;
            }
            $incomingName = $dto->threadType === 'group'
                ? ($dto->threadTitle ?: $dto->senderDisplayName)
                : $dto->senderDisplayName;
            if (
                $incomingName
                && (! $contact->display_name || str_starts_with($contact->display_name, 'Khách ') || str_starts_with($contact->display_name, 'Nhóm Zalo '))
            ) {
                $contactUpdates['display_name'] = $incomingName;
            }
            if ($dto->senderAvatarUrl && ! $contact->avatar_url) {
                $contactUpdates['avatar_url'] = $dto->senderAvatarUrl;
            }
            if ($contactUpdates !== []) {
                $contact->forceFill($contactUpdates)->save();
            }

            $normalizedThreadType = $dto->threadType === 'group' ? 'group' : 'user';
            $configService = app(OmniInboxConfigService::class);
            $isExecutiveChannel = $configService->isExecutiveChannel($channel);

            /** @var InboxConversation $conversation */
            $conversation = InboxConversation::query()->firstOrCreate(
                [
                    'inbox_channel_id' => $channel->id,
                    'inbox_contact_id' => $contact->id,
                ],
                [
                    'thread_type'          => $normalizedThreadType,
                    'is_executive_room'    => $isExecutiveChannel,
                    'status'               => ConversationStatus::Open->value,
                    'ai_mode'              => $configService->defaultAiMode($channel),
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

            // Chống trùng echo cho tin do chính hệ thống (AI / nhân viên trên web OmniInbox) vừa gửi.
            if ($dto->isEcho && $dto->senderRole !== 'owner' && $this->matchesRecentAppOutbound($conversation, $dto)) {
                return ['message' => null, 'contact' => $contact, 'conversation' => $conversation];
            }

            $isEcho = $dto->isEcho;
            $replyToMessageId = $this->resolveInboundReplyToMessageId($conversation->id, $dto->rawPayload);
            $payloadMeta = $dto->rawPayload;
            if ($dto->senderUid !== null && trim($dto->senderUid) !== '' && ! isset($payloadMeta['sender_uid'])) {
                $payloadMeta['sender_uid'] = trim($dto->senderUid);
            }
            if ($dto->senderRole !== '' && ! isset($payloadMeta['sender_role'])) {
                $payloadMeta['sender_role'] = $dto->senderRole;
            }

            /** @var InboxMessage $message */
            $message = InboxMessage::query()->create([
                'conversation_id'       => $conversation->id,
                'direction'             => $isEcho ? MessageDirection::Outbound->value : MessageDirection::Inbound->value,
                'sender_type'           => $isEcho ? MessageSenderType::Staff->value : MessageSenderType::Customer->value,
                'external_message_id'   => $dto->externalMessageId,
                'reply_to_message_id'   => $replyToMessageId,
                'message_type'          => $dto->messageType,
                'content'               => $dto->content,
                'attachments_json'      => $dto->attachments !== [] ? $dto->attachments : null,
                'delivery_status'       => $isEcho ? MessageDeliveryStatus::Sent->value : MessageDeliveryStatus::Delivered->value,
                'platform_payload_json' => $payloadMeta !== [] ? $payloadMeta : null,
                'sent_at'               => $now,
            ]);

            $preview = $this->buildPreview($dto);
            $mergedContext = $dto->context !== []
                ? array_merge($conversation->context_json ?? [], $dto->context)
                : $conversation->context_json;

            $shouldSummonAiReply = false;

            if ($isEcho) {
                $convUpdates = array_merge([
                    'thread_type'                => $normalizedThreadType,
                    'is_executive_room'          => $isExecutiveChannel ? true : (bool) ($conversation->is_executive_room ?? false),
                    'unread_count'               => 0,
                    'needs_human_attention'      => false,
                    'debounce_token'             => Str::random(24),
                    'pending_ai_draft_text'      => null,
                    'pending_ai_draft_meta_json' => null,
                    'last_message_preview'       => $preview,
                    'last_message_at'            => $now,
                    'context_json'               => $mergedContext,
                ], app(ConversationSeenWatermarkService::class)->staffMessageAttributes($conversation, $message, $now));

                $isInternalRoom = $conversation->isInternalAssistantRoom() || $isExecutiveChannel;
                $cmdText = mb_strtolower(trim((string) ($dto->content ?? '')), 'UTF-8');
                $isOwnerSummoningBot = ! $isInternalRoom
                    && $dto->senderRole === 'owner'
                    && $cmdText !== '/ai off'
                    && $channel->setting('group_enabled') !== false
                    && $configService->messageMentionsBot($channel, $message);

                if ($cmdText === '/ai on' || $isOwnerSummoningBot) {
                    $convUpdates['ai_paused_until'] = null;
                    if ($conversation->ai_mode === ConversationAiMode::HumanTakeover->value) {
                        $convUpdates['ai_mode'] = ConversationAiMode::AiAuto->value;
                    }
                    $shouldSummonAiReply = $isOwnerSummoningBot;
                } elseif ($cmdText === '/ai off') {
                    $convUpdates['ai_mode'] = ConversationAiMode::HumanTakeover->value;
                    $convUpdates['ai_paused_until'] = null;
                } elseif (! $isInternalRoom && $conversation->ai_mode === ConversationAiMode::AiAuto->value) {
                    $pauseMinutes = $dto->senderRole === 'owner'
                        ? $configService->ownerPauseMinutes($channel)
                        : $channel->humanPauseMinutes();
                    $convUpdates['ai_paused_until'] = $now->copy()->addMinutes($pauseMinutes);
                }

                $conversation->forceFill($convUpdates)->save();

                if (
                    (! empty($convUpdates['ai_paused_until']) || ($convUpdates['ai_mode'] ?? null) === ConversationAiMode::HumanTakeover->value)
                    && app()->bound(WorkflowDispatcherContract::class)
                ) {
                    app(WorkflowDispatcherContract::class)->pauseTimeoutForCorrelation('inbox_conversation', (int) $conversation->id);
                }
            } else {
                $isInternalRoom = $conversation->isInternalAssistantRoom() || $isExecutiveChannel;
                $conversation->forceFill([
                    'thread_type'              => $normalizedThreadType,
                    'is_executive_room'        => $isExecutiveChannel ? true : (bool) ($conversation->is_executive_room ?? false),
                    'status'                   => $conversation->status === ConversationStatus::Resolved->value
                        ? ConversationStatus::Open->value
                        : $conversation->status,
                    'unread_count'             => $isInternalRoom ? 0 : ((int) $conversation->unread_count) + 1,
                    'debounce_token'           => Str::random(24),
                    'last_message_preview'     => $preview,
                    'last_message_at'          => $now,
                    'last_customer_message_at' => $now,
                    'context_json'             => $mergedContext,
                ])->save();
            }

            $channel->forceFill(['last_webhook_at' => now()])->save();

            return [
                'message'              => $message,
                'contact'              => $contact,
                'conversation'         => $conversation,
                'shouldSummonAiReply'  => $shouldSummonAiReply,
            ];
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
        $shouldSummonAiReply = (bool) ($result['shouldSummonAiReply'] ?? false);

        $this->enrichContactProfileIfMissing($channel, $contact);

        if ($conversation->isTrainingRoom()) {
            if ($dto->isEcho) {
                OutboundMessageSent::dispatch($conversation, $message);
            } else {
                InboundMessageReceived::dispatch($conversation, $message);
            }

            if (app(TrainingRoomService::class)->isTrainingTriggerMessage($channel, $message)) {
                ProcessTrainingCommandJob::dispatch($conversation->id, $message->id);
            }

            return $message;
        }

        if ($conversation->isExecutiveRoom()) {
            if ($dto->isEcho) {
                OutboundMessageSent::dispatch($conversation, $message);
            } else {
                InboundMessageReceived::dispatch($conversation, $message);
            }

            if (app(ExecutiveZaloBridgeService::class)->shouldTriggerForMessage($channel, $conversation, $message)) {
                ProcessExecutiveZaloJob::dispatch($conversation->id, $message->id);
            }

            return $message;
        }

        if ($dto->isEcho) {
            OutboundMessageSent::dispatch($conversation, $message);

            if ($shouldSummonAiReply && ! empty($conversation->debounce_token)) {
                ProcessInboundDebounceJob::dispatch(
                    $conversation->id,
                    (string) $conversation->debounce_token,
                    false,
                )->delay(now()->addSeconds(app(OmniInboxConfigService::class)->debounceSeconds($channel)));
            } elseif ($dto->senderRole === 'owner' && ! empty($conversation->debounce_token)) {
                ProcessInboundDebounceJob::dispatch(
                    $conversation->id,
                    (string) $conversation->debounce_token,
                    true,
                )->delay(now()->addSeconds(min(10, app(OmniInboxConfigService::class)->debounceSeconds($channel))));
            }
        } else {
            app(ConversationTypingStateService::class)->clearForConversation((int) $conversation->id);
            InboundMessageReceived::dispatch($conversation, $message);
        }

        return $message;
    }

    /**
     * CHỨC NĂNG: Tra `inbox_messages.id` của tin nhắn gốc khi khách/nhân viên thực hiện Reply Quote trên Zalo/Messenger.
     * INPUT: int $conversationId, array<string, mixed> $rawPayload. OUTPUT: ?int.
     *
     * @param  array<string, mixed>  $rawPayload
     */
    private function resolveInboundReplyToMessageId(int $conversationId, array $rawPayload): ?int
    {
        $quotedExternalId = trim((string) (
            data_get($rawPayload, 'inbound_quote.msg_id')
            ?? data_get($rawPayload, 'message.reply_to.mid')
            ?? ''
        ));

        if ($quotedExternalId === '') {
            return null;
        }

        $matchedId = InboxMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('external_message_id', $quotedExternalId)
            ->value('id');

        return $matchedId !== null ? (int) $matchedId : null;
    }

    /**
     * CHỨC NĂNG: Kiểm tra echo có khớp với tin outbound do chính OmniInbox/AI vừa gửi (tránh trùng do race-condition
     * hoặc khi driver tách 1 tin thành nhiều request text + ảnh trên Facebook/Zalo).
     * INPUT: InboxConversation $conversation, InboundMessageDto $dto. OUTPUT: bool.
     */
    private function matchesRecentAppOutbound(InboxConversation $conversation, InboundMessageDto $dto): bool
    {
        $recentOutbounds = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->where(static function ($q): void {
                $q->where('sender_type', MessageSenderType::AiAuto->value)
                    ->orWhereNotNull('sender_user_id');
            })
            ->where('created_at', '>=', now()->subSeconds(20))
            ->orderByDesc('id')
            ->limit(10)
            ->get();

        if ($recentOutbounds->isEmpty()) {
            return false;
        }

        $incomingText = trim((string) ($dto->content ?? ''));

        foreach ($recentOutbounds as $candidate) {
            $candidateText = trim((string) ($candidate->content ?? ''));

            if ($incomingText !== '' && $candidateText !== '' && $candidateText === $incomingText) {
                if (
                    ($candidate->external_message_id === null || $candidate->external_message_id === '')
                    && $dto->externalMessageId !== null
                    && $dto->externalMessageId !== ''
                ) {
                    $candidate->forceFill(['external_message_id' => $dto->externalMessageId])->save();
                }

                return true;
            }

            if (
                $incomingText === ''
                && $dto->attachments !== []
                && is_array($candidate->attachments_json)
                && $candidate->attachments_json !== []
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Bổ sung tên và avatar thật của khách hàng từ nền tảng (Facebook/Zalo) khi liên hệ mới chỉ có tên tạm.
     * INPUT: InboxChannel $channel, InboxContact $contact.
     * OUTPUT: void. SIDE EFFECT: gọi HTTP ngoài transaction và UPDATE `display_name`/`avatar_url`.
     */
    private function enrichContactProfileIfMissing(InboxChannel $channel, InboxContact $contact): void
    {
        if (! str_starts_with((string) $contact->display_name, 'Khách ') && $contact->avatar_url) {
            return;
        }

        $driver = $this->drivers->forChannel($channel);
        if (! method_exists($driver, 'fetchSenderProfile')) {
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

    /**
     * CHỨC NĂNG: Tạo chuỗi mô tả ngắn (tối đa 280 ký tự) hiển thị ở danh sách hội thoại cột trái.
     * INPUT: InboundMessageDto $dto. OUTPUT: string.
     */
    private function buildPreview(InboundMessageDto $dto): string
    {
        $text = trim((string) ($dto->content ?? ''));
        if ($text !== '') {
            return Str::limit($text, 280);
        }

        if ($dto->messageType === MessageType::Sticker->value) {
            return '[Đã gửi sticker]';
        }

        if ($dto->messageType === MessageType::Image->value) {
            return '[Đã gửi hình ảnh]';
        }

        if ($dto->attachments !== []) {
            return '[Đã gửi tệp đính kèm]';
        }

        return '[Tin nhắn mới]';
    }
}
