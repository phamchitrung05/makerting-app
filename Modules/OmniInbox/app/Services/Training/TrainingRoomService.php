<?php

namespace Modules\OmniInbox\Services\Training;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandDto;
use Modules\AiAgentStudio\Ai\Train\StudioTrainCommandParser;
use Modules\AiAgentStudio\Contracts\StudioTrainerContract;
use Modules\AiAgentStudio\DTOs\NaturalTrainInputDto;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter cổng Zalo/Messenger cho Phòng Train AI
 * (`TrainingRoomService`).
 * =====================================================================
 *
 * Chỉ đảm nhận phần đặc thù của hộp thư `OmniInbox`:
 * - Kiểm tra cờ `is_training`, trigger (`/` lệnh, `@tag` Bot/Agent, Reply tin AI)
 *   và khóa bảo mật UID (`owner_zalo_uids`).
 * - Gom ngữ cảnh từ `inbox_messages`, giữ mốc `/reset` và pointer
 *   `pending_training_draft` trong `inbox_conversations.context_json`.
 * - Ủy quyền toàn bộ phân tích, thực thi lệnh & Train tự nhiên sang
 *   `Modules\AiAgentStudio\Ai\Train` (`StudioTrainerContract`), sau đó đẩy
 *   phản hồi ra kênh qua `SendOutboundMessageJob`.
 * =====================================================================
 */
class TrainingRoomService
{
    public const DEFAULT_TEST_AGENT_CODE = 'omni_inbox.sales_consultant';

    public function __construct(
        protected readonly StudioTrainCommandParser $parser,
        protected readonly StudioTrainerContract $studioTrainer,
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có chứa trigger lệnh `/`, `@tag` Bot/Agent hay Reply tin AI trong Phòng Train.
     */
    public function isTrainingTriggerMessage(InboxChannel $channel, InboxMessage $message): bool
    {
        $content = (string) ($message->content ?? '');
        if (str_starts_with(trim($content), '/')) {
            return true;
        }

        if ($this->config->messageMentionsBot($channel, $message)) {
            return true;
        }

        if ($this->parser->detectAgentMentionInText($content)['agentCode'] !== null) {
            return true;
        }

        return $this->isReplyToBotMessage($message);
    }

    /**
     * CHỨC NĂNG: Kiểm tra chặt người gửi có UID nằm trong `owner_zalo_uids` của kênh hay không.
     */
    public function isAuthorizedOwner(InboxChannel $channel, InboxMessage $message): bool
    {
        $senderUid = trim((string) data_get($message->platform_payload_json, 'sender_uid', ''));
        if ($senderUid === '') {
            return false;
        }

        return in_array($senderUid, $this->resolveOwnerUids($channel), true);
    }

    /**
     * CHỨC NĂNG: Tiếp nhận tin nhắn trong Phòng Train, xác thực quyền, ủy quyền `AiAgentStudio\Ai\Train`
     * và đẩy phản hồi ra Zalo/Messenger.
     *
     * @return array<string, mixed>
     */
    public function handleMessage(InboxConversation $conversation, InboxMessage $triggerMessage): array
    {
        $conversation->loadMissing(['channel', 'contact']);
        $channel = $conversation->channel;

        if (! $conversation->isTrainingRoom() || $channel === null) {
            return ['status' => 'ignored', 'reason' => 'not_training_room'];
        }

        $content = trim((string) ($triggerMessage->content ?? ''));
        $mentionsBot = $this->config->messageMentionsBot($channel, $triggerMessage);
        $repliesToBot = $this->isReplyToBotMessage($triggerMessage);
        $cmd = $this->parser->parse($content, $mentionsBot, $repliesToBot);

        // Chặn tuyệt đối mọi lệnh `/`, `@tag` hoặc Reply Bot từ người không thuộc `owner_zalo_uids`.
        if (! $this->isAuthorizedOwner($channel, $triggerMessage)) {
            if (str_starts_with($content, '/') || $cmd !== null) {
                $reply = 'Từ chối: chỉ Chủ shop (UID trong `owner_zalo_uids`) mới có quyền thực thi lệnh train AI.';
                $this->dispatchTrainingReply($conversation, $reply, (int) $triggerMessage->id);

                return ['status' => 'denied', 'reason' => 'unauthorized_sender'];
            }

            return ['status' => 'ignored', 'reason' => 'non_owner_casual'];
        }

        if ($cmd === null) {
            if (str_starts_with($content, '/')) {
                $reply = 'Không nhận diện được lệnh. Gõ `/help` để xem danh sách lệnh train AI.';
                $this->dispatchTrainingReply($conversation, $reply, (int) $triggerMessage->id);

                return ['status' => 'unknown_command'];
            }

            return ['status' => 'ignored', 'reason' => 'casual_chat'];
        }

        if ($cmd->command === StudioTrainCommandDto::CMD_RESET) {
            $result = $this->handleReset($conversation, $triggerMessage);
            $this->dispatchTrainingReply($conversation, (string) $result['reply'], (int) $triggerMessage->id);

            return $result;
        }

        $input = $this->buildTrainerInput($conversation, $channel, $triggerMessage, $cmd);
        $autoApprove = (bool) data_get($conversation->context_json, 'auto_approve_owner_training', true);
        $dto = $this->studioTrainer->handleCommand($cmd, $input, $autoApprove);

        if ($dto->draftItemId !== null) {
            $this->storePendingDraftPointer($conversation, $dto->draftItemId, $dto->agentCode, $triggerMessage);
        } elseif ($dto->shouldClearPendingDraft) {
            $this->clearPendingDraftPointer($conversation, $cmd->targetId);
        }

        if ($dto->reply !== '' || $dto->attachments !== []) {
            $this->dispatchTrainingReply($conversation, $dto->reply, (int) $triggerMessage->id, $dto->attachments);
        }

        return [
            'status'      => $dto->status,
            'command'     => $dto->command ?: $cmd->command,
            'intent'      => $dto->intent,
            'agent_code'  => $dto->agentCode,
            'item_id'     => $dto->itemId ?? $dto->approvedItemId ?? $dto->draftItemId,
            'items'       => $dto->items,
            'attachments' => $dto->attachments,
            'reply'       => $dto->reply,
        ];
    }

    /**
     * CHỨC NĂNG: Ghi mốc `training_reset_after_message_id` trên `inbox_conversations.context_json`.
     *
     * @return array<string, mixed>
     */
    protected function handleReset(InboxConversation $conversation, InboxMessage $triggerMessage): array
    {
        $context = is_array($conversation->context_json) ? $conversation->context_json : [];
        $context['training_reset_after_message_id'] = (int) $triggerMessage->id;

        $conversation->forceFill(['context_json' => $context])->save();
        ConversationUpdated::dispatch($conversation->fresh(), null, 'training_reset');

        return [
            'status'                          => 'ok',
            'command'                         => 'reset',
            'training_reset_after_message_id' => (int) $triggerMessage->id,
            'reply'                           => "🔄 Đã đặt lại mốc phiên test từ tin #{$triggerMessage->id}. Mọi lệnh `/test` tiếp theo sẽ bắt đầu sạch như hội thoại mới.",
        ];
    }

    /**
     * CHỨC NĂNG: Chuyển ngữ cảnh hội thoại `OmniInbox` sang DTO thuần cho `AiAgentStudio\Ai\Train`.
     */
    protected function buildTrainerInput(
        InboxConversation $conversation,
        InboxChannel $channel,
        InboxMessage $triggerMessage,
        StudioTrainCommandDto $cmd,
    ): NaturalTrainInputDto {
        $transcript = $cmd->command === StudioTrainCommandDto::CMD_TEST
            ? $this->buildTestWindowTranscript($conversation, (int) $triggerMessage->id)
            : $this->buildRecentContextTranscript($conversation, (int) $triggerMessage->id);

        $targetAgentCode = $cmd->agentHint ?: $this->config->agentPresetKey($channel);
        $pendingDraftId = (int) data_get($conversation->context_json, 'pending_training_draft.item_id', 0);
        $modelTarget = $this->config->resolveAiModelTarget(analysisOnly: true);

        $effectiveUserId = $conversation->assigned_user_id
            ? (int) $conversation->assigned_user_id
            : $this->config->executiveAdminUserId($channel, $conversation);

        return new NaturalTrainInputDto(
            message: $cmd->body !== '' ? $cmd->body : trim((string) ($triggerMessage->content ?? '')),
            targetAgentCode: $targetAgentCode !== '' ? $targetAgentCode : self::DEFAULT_TEST_AGENT_CODE,
            defaultDomain: KnowledgeDomain::ChungToanShop->value,
            transcript: $transcript,
            pendingDraftItemId: $pendingDraftId > 0 ? $pendingDraftId : null,
            sourceModule: 'omni_inbox',
            sourceRefType: 'inbox_conversation',
            sourceRefId: (int) $conversation->id,
            channelScopeId: (int) $channel->id,
            userId: $effectiveUserId,
            channelGroupId: $channel->channel_group_id ? (int) $channel->channel_group_id : null,
            aiPersonaName: $this->config->aiPersonaName($channel),
            channelLabel: "{$channel->name} ({$channel->platform})",
            contextVariables: array_filter([
                'inbox_conversation_id' => (int) $conversation->id,
                'inbox_channel_id'      => (int) $channel->id,
                'writing_profile_id'    => $this->config->defaultWritingProfileId($channel, $conversation),
                'visual_style_id'       => $this->config->defaultVisualStyleId($channel, $conversation),
            ], static fn ($v): bool => $v !== null),
            providerKey: $modelTarget['provider_key'],
            modelId: $modelTarget['model_id'],
            timeoutSeconds: $this->config->aiTimeoutSeconds(),
        );
    }

    /**
     * @return list<array{role: string, text: string}>
     */
    protected function buildRecentContextTranscript(InboxConversation $conversation, int $beforeMessageId, int $limit = 10): array
    {
        $afterId = (int) data_get($conversation->context_json, 'training_reset_after_message_id', 0);

        /** @var Collection<int, InboxMessage> $messages */
        $messages = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->when($afterId > 0, static fn ($q) => $q->where('id', '>', $afterId))
            ->where('id', '<', $beforeMessageId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        $transcript = [];
        foreach ($messages as $msg) {
            $text = trim((string) ($msg->content ?? ''));
            if ($text === '' || str_starts_with($text, '/')) {
                continue;
            }
            if ($msg->sender_type === MessageSenderType::AiAuto->value && $this->isTransientTrainerErrorMessage($text)) {
                continue;
            }
            $role = $msg->direction === MessageDirection::Outbound->value
                ? ($msg->sender_type === MessageSenderType::AiAuto->value ? 'Bot AI' : 'Chủ shop/NV')
                : 'Thành viên nhóm';
            $transcript[] = ['role' => $role, 'text' => $text];
        }

        return $transcript;
    }

    /**
     * CHỨC NĂNG: Nhận diện tin báo lỗi kỹ thuật cũ của Bot Trainer để lọc khỏi ngữ cảnh (tránh LLM bị nhiễm lỗi lặp lại).
     */
    protected function isTransientTrainerErrorMessage(string $text): bool
    {
        $lower = mb_strtolower($text, 'UTF-8');
        foreach ([
            'chưa kết nối được llm',
            'chưa đúng định dạng json',
            'không chạy thử được agent',
            'không chạy test được agent',
            'từ chối: chỉ chủ shop',
            'không nhận diện được lệnh',
        ] as $needle) {
            if (str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{role: string, text: string}>
     */
    protected function buildTestWindowTranscript(InboxConversation $conversation, int $beforeMessageId, int $limit = 12): array
    {
        $afterId = (int) data_get($conversation->context_json, 'training_reset_after_message_id', 0);

        /** @var Collection<int, InboxMessage> $messages */
        $messages = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->when($afterId > 0, static fn ($q) => $q->where('id', '>', $afterId))
            ->where('id', '<', $beforeMessageId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();

        $transcript = [];
        foreach ($messages as $msg) {
            $text = trim((string) ($msg->content ?? ''));
            if ($text === '') {
                continue;
            }

            if ($msg->sender_type === MessageSenderType::AiAuto->value) {
                if (! str_starts_with($text, '🧪 [TEST') && ! str_starts_with($text, '🧪 [Thử trả lời')) {
                    continue;
                }
                $cleanAi = trim((string) preg_replace('/^🧪\s*\[[^\]]+\]\s*/u', '', $text));
                if ($cleanAi !== '') {
                    $transcript[] = ['role' => 'AI', 'text' => $cleanAi];
                }

                continue;
            }

            $parsed = $this->parser->parse($text, false);
            if ($parsed !== null && $parsed->command === StudioTrainCommandDto::CMD_TEST && $parsed->body !== '') {
                $transcript[] = ['role' => 'Khách test', 'text' => $parsed->body];
            }
        }

        return $transcript;
    }

    protected function storePendingDraftPointer(
        InboxConversation $conversation,
        int $draftItemId,
        ?string $agentCode,
        InboxMessage $triggerMessage,
    ): void {
        $context = is_array($conversation->context_json) ? $conversation->context_json : [];
        $context['pending_training_draft'] = [
            'item_id'        => $draftItemId,
            'agent_code'     => $agentCode,
            'created_by_uid' => trim((string) data_get($triggerMessage->platform_payload_json, 'sender_uid', '')),
            'created_at'     => now()->toIso8601String(),
        ];

        $conversation->forceFill(['context_json' => $context])->save();
        ConversationUpdated::dispatch($conversation->fresh(), null, 'training_draft_pending');
    }

    protected function clearPendingDraftPointer(InboxConversation $conversation, ?int $explicitId): void
    {
        $context = is_array($conversation->context_json) ? $conversation->context_json : [];
        if (! array_key_exists('pending_training_draft', $context)) {
            return;
        }

        $currentId = (int) data_get($context, 'pending_training_draft.item_id', 0);
        if ($explicitId !== null && $explicitId > 0 && $currentId > 0 && $explicitId !== $currentId) {
            return;
        }

        unset($context['pending_training_draft']);
        $conversation->forceFill(['context_json' => $context])->save();
        ConversationUpdated::dispatch($conversation->fresh(), null, 'training_draft_resolved');
    }

    protected function isReplyToBotMessage(InboxMessage $message): bool
    {
        $replyId = (int) ($message->reply_to_message_id ?? 0);
        if ($replyId <= 0) {
            return false;
        }

        return InboxMessage::query()
            ->where('id', $replyId)
            ->where('conversation_id', $message->conversation_id)
            ->where('sender_type', MessageSenderType::AiAuto->value)
            ->exists();
    }

    /**
     * CHỨC NĂNG: Lưu tin nhắn phản hồi (kèm ảnh/file nếu tool sinh ảnh báo giá) từ Phòng Train và đẩy `SendOutboundMessageJob`.
     *
     * @param  list<array<string, mixed>>  $attachments
     */
    protected function dispatchTrainingReply(
        InboxConversation $conversation,
        string $replyText,
        ?int $replyToMessageId = null,
        array $attachments = [],
    ): InboxMessage {
        $now = now();
        $cleanText = trim($replyText);
        $messageType = ($attachments !== [] && $cleanText === '')
            ? MessageType::Image->value
            : MessageType::Text->value;

        /** @var InboxMessage $outbound */
        $outbound = InboxMessage::query()->create([
            'conversation_id'     => $conversation->id,
            'direction'           => MessageDirection::Outbound->value,
            'sender_type'         => MessageSenderType::AiAuto->value,
            'reply_to_message_id' => $replyToMessageId,
            'message_type'        => $messageType,
            'content'             => $cleanText !== '' ? $cleanText : null,
            'attachments_json'    => $attachments !== [] ? $attachments : null,
            'delivery_status'     => MessageDeliveryStatus::Pending->value,
            'sent_at'             => $now,
        ]);

        $preview = $cleanText !== ''
            ? Str::limit($cleanText, 280)
            : '[Phòng Train AI đã gửi hình ảnh]';

        $conversation->forceFill([
            'last_message_preview' => $preview,
            'last_message_at'      => $now,
        ])->save();

        SendOutboundMessageJob::dispatch($outbound->id);

        return $outbound;
    }

    /**
     * @return list<string>
     */
    protected function resolveOwnerUids(InboxChannel $channel): array
    {
        return $this->config->ownerUids($channel);
    }
}
