<?php

namespace Modules\OmniInbox\Services\Executive;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\Ai\Skills\CentralAssistantSkill;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\OmniInbox\Ai\Memory\ConversationRollingSummaryService;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationMediaService;
use Modules\OmniInbox\Services\InboundImageVisionService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\OmniInbox\Services\Orchestrator\AiReplyPostProcessor;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối cổng Zalo / Messenger cho Center Agent
 * (`ExecutiveZaloBridgeService`) — Task 4.2.
 * =====================================================================
 *
 * Hỗ trợ song song cả 2 chế độ an toàn tuyệt đối theo `owner_zalo_uids`:
 * - Cách A (`inbox_conversations.is_executive_room = true`): Nhóm Điều hành
 *   riêng cho Chủ shop nằm ngay trên kênh Zalo chính của shop.
 * - Cách B (`inbox_channels.settings_json.is_executive_channel = true`):
 *   Kênh Zalo cá nhân phụ chuyên làm Trợ lý riêng cho Chủ shop nhắn 1-1.
 *
 * Bảo mật bắt buộc:
 * - Bỏ qua mọi echo của chính Bot (`sender_type = ai_auto`, `sender_role = assistant`, `is_self = true`).
 * - Chỉ tiếp nhận tin từ UID nằm trong `owner_zalo_uids` của kênh; người lạ bị im lặng 100%.
 * - Gắn `userId` quản trị hợp lệ vào `AgentExecutionContext` để kiểm quyền Spatie
 *   của `studio.executive_summary` & `studio.query_data` + bật `allow_knowledge_write = true`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - shouldTriggerForMessage(): kiểm tra tin nhắn có hợp lệ kích hoạt Center Agent không.
 * - isAuthorizedOwner(): xác thực UID người gửi nằm trong `owner_zalo_uids`.
 * - handleMessage(): điều phối `/reset`, `/help` hoặc gọi `AgentStudioRunner` và gửi trả lời.
 * - handleReset() / buildExecutivePrompt() / ensureCenterAgentSynced(): quản lý mốc reset, prompt & đồng bộ preset.
 * - isSelfBotMessage() / isReplyToBotMessage() / mentionsCenterAlias() / dispatchReply(): helper bảo vệ & gửi tin.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, `InboxConversation`, `InboxMessage` từ luồng ingest / job.
 * - OUTPUT: `bool` điều kiện kích hoạt hoặc mảng kết quả thực thi & đẩy `SendOutboundMessageJob`.
 * =====================================================================
 */
class ExecutiveZaloBridgeService
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly AgentStudioRunner $runner,
        protected readonly ConversationWindowMemory $windowMemory,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra nhanh lúc ingest xem tin nhắn có hợp lệ kích hoạt Center Agent không.
     */
    public function shouldTriggerForMessage(
        InboxChannel $channel,
        InboxConversation $conversation,
        InboxMessage $message,
    ): bool {
        if (! $conversation->isExecutiveRoom() && ! $this->config->isExecutiveChannel($channel)) {
            return false;
        }

        if ($this->isSelfBotMessage($message)) {
            return false;
        }

        if (! $this->isAuthorizedOwner($channel, $conversation, $message)) {
            return false;
        }

        $content = trim((string) ($message->content ?? ''));
        $hasAttachments = is_array($message->attachments_json) && $message->attachments_json !== [];
        if ($content === '' && ! $hasAttachments) {
            return false;
        }

        // Cho phép chủ shop tùy chọn bật `executive_require_mention` trong Group nếu muốn trò chuyện nội bộ không gọi bot.
        if (
            ($conversation->thread_type ?? 'user') === 'group'
            && (bool) data_get($conversation->context_json, 'executive_require_mention', false)
        ) {
            $lower = mb_strtolower($content, 'UTF-8');
            if (in_array($lower, ['/reset', '/help'], true)) {
                return true;
            }

            return $this->config->messageMentionsBot($channel, $message)
                || $this->mentionsCenterAlias($content)
                || $this->isReplyToBotMessage($message);
        }

        return true;
    }

    /**
     * CHỨC NĂNG: Xác thực người gửi có UID thuộc `owner_zalo_uids` của kênh hay không.
     */
    public function isAuthorizedOwner(
        InboxChannel $channel,
        InboxConversation $conversation,
        InboxMessage $message,
    ): bool {
        if ($this->isSelfBotMessage($message)) {
            return false;
        }

        $ownerUids = $this->config->ownerUids($channel);
        if ($ownerUids === []) {
            return false;
        }

        $senderUid = trim((string) data_get($message->platform_payload_json, 'sender_uid', ''));
        if ($senderUid === '' && ($conversation->thread_type ?? 'user') === 'user' && $message->direction === MessageDirection::Inbound->value) {
            $conversation->loadMissing('contact');
            $senderUid = trim((string) ($conversation->contact?->external_user_id ?? ''));
        }

        if ($senderUid === '') {
            return false;
        }

        return in_array($senderUid, $ownerUids, true);
    }

    /**
     * CHỨC NĂNG: Xử lý lượt nhắn của Chủ shop, chạy `studio.central_assistant` và đẩy trả lời ra Zalo.
     *
     * @return array<string, mixed>
     */
    public function handleMessage(InboxConversation $conversation, InboxMessage $triggerMessage): array
    {
        $conversation->loadMissing(['channel', 'contact']);
        $channel = $conversation->channel;

        if ($channel === null || ! $conversation->isExecutiveRoom()) {
            return ['status' => 'ignored', 'reason' => 'not_executive_room'];
        }

        if ($this->isSelfBotMessage($triggerMessage) || ! $this->isAuthorizedOwner($channel, $conversation, $triggerMessage)) {
            return ['status' => 'ignored', 'reason' => 'unauthorized_sender'];
        }

        $content = trim((string) ($triggerMessage->content ?? ''));
        $lower = mb_strtolower($content, 'UTF-8');
        $replyToId = ($conversation->thread_type ?? 'user') === 'group' ? (int) $triggerMessage->id : null;

        if ($lower === '/reset') {
            return $this->handleReset($conversation, $triggerMessage, $replyToId);
        }

        if ($lower === '/help') {
            $helpText = implode("\n", [
                '🤖 **Trợ lý Điều hành Trung tâm (Center Agent)**',
                'Anh/chị có thể nhắn hỏi tự nhiên bằng tiếng Việt mọi lúc:',
                '- Báo cáo số liệu: *"Hôm nay mấy đơn, doanh thu & công nợ bao nhiêu?"*, *"Có khách nào đang chờ nhân viên trên Zalo/FB?"*, *"Có job AI nào lỗi không?"*',
                '- Soi chi tiết: *"Xem tin nhắn khách Lê Tiến"*, *"Đơn trễ hẹn giao gồm những đơn nào?"*',
                '- Dặn việc nội bộ: *"Nhớ từ nay quy định chiết khấu sỉ là..."* (tự lưu vào kho `noi_bo_quan_ly`).',
                '- Lệnh nhanh: `/reset` (làm mới ngữ cảnh hỏi đáp), `/help`.',
            ]);
            $this->dispatchReply($conversation, $helpText, $replyToId);

            return ['status' => 'ok', 'command' => 'help', 'reply' => $helpText];
        }

        $adminUserId = $this->config->executiveAdminUserId($channel, $conversation);
        if ($adminUserId === null) {
            $missingAdminMsg = 'Chưa gắn tài khoản Admin đại diện quyền (`executive_admin_user_id`) cho kênh/phòng Điều hành này. Vui lòng chọn trong cài đặt OmniInbox để Center Agent có quyền tra cứu dữ liệu.';
            $this->dispatchReply($conversation, $missingAdminMsg, $replyToId);

            return ['status' => 'blocked', 'reason' => 'missing_admin_user'];
        }

        $centerAgent = $this->ensureCenterAgentSynced();

        $promptPack = $this->buildExecutivePrompt($conversation, $channel, $triggerMessage);
        $modelTarget = $this->resolveCenterAgentModelTarget($centerAgent);

        try {
            $result = $this->runner->runSync(new AgentRunInputDto(
                agentCodeOrId: CentralAssistantPreset::CODE,
                prompt: $promptPack['prompt'],
                attachments: [],
                context: new AgentExecutionContext(
                    userId: $adminUserId,
                    channelGroupId: $channel->channel_group_id ? (int) $channel->channel_group_id : null,
                    conversationId: null,
                    variables: [
                        'allow_knowledge_write'   => true,
                        'is_executive_room'       => true,
                        'inbox_channel_id'        => (int) $channel->id,
                        'inbox_conversation_id'   => (int) $conversation->id,
                        'writing_profile_applied' => $promptPack['writing_profile_applied'],
                    ],
                ),
                overrideProviderKey: $modelTarget['provider_key'],
                overrideModelId: $modelTarget['model_id'],
                timeout: $this->config->aiTimeoutSeconds(),
                operation: 'omni_inbox_executive_zalo',
            ));
        } catch (Throwable $e) {
            $errReply = '⚠️ Em gặp lỗi khi xử lý yêu cầu Center Agent: ' . Str::limit($e->getMessage(), 220);
            $this->dispatchReply($conversation, $errReply, $replyToId);

            return ['status' => 'error', 'message' => $e->getMessage()];
        }

        $replyText = trim((string) $result->text);
        $attachments = app(AiReplyPostProcessor::class)->extractGeneratedAttachments($result->toolTraces);
        if ($attachments !== []) {
            $mediaService = app(ConversationMediaService::class);
            foreach ($attachments as $att) {
                if (! empty($att['media_asset_id'])) {
                    try {
                        $mediaService->attachAsset($conversation, (int) $att['media_asset_id'], 'ai_design');
                    } catch (Throwable) {
                        // Bỏ qua lỗi gắn liên kết phụ để không chặn gửi ảnh.
                    }
                }
            }
        }

        if ($replyText === '' && $attachments === []) {
            $replyText = 'Em đã tiếp nhận yêu cầu nhưng chưa nhận được nội dung phản hồi từ model AI. Anh/chị thử hỏi lại giúp em nhé.';
        }

        $this->syncDelegationPendingContext($conversation, $result->toolTraces);
        $this->dispatchReply($conversation, $replyText, $replyToId, $result->executionId, $attachments);
        $this->scheduleRollingSummaryIfNeeded($conversation);

        return [
            'status'       => 'ok',
            'agent_code'   => $result->agentCode,
            'execution_id' => $result->executionId,
            'reply'        => $replyText,
            'attachments'  => $attachments,
        ];
    }

    /**
     * CHỨC NĂNG: Lưu mốc reset ngữ cảnh hội thoại Center Agent (`0` tốn LLM).
     *
     * @return array<string, mixed>
     */
    protected function handleReset(InboxConversation $conversation, InboxMessage $triggerMessage, ?int $replyToId): array
    {
        $context = is_array($conversation->context_json) ? $conversation->context_json : [];
        $context['executive_reset_after_message_id'] = (int) $triggerMessage->id;

        $conversation->forceFill([
            'context_json'         => $context,
            'rolling_summary_json' => null,
        ])->save();
        ConversationUpdated::dispatch($conversation->fresh(), null, 'executive_reset');

        $reply = "🔄 Đã làm mới mạch trò chuyện với Center Agent từ tin #{$triggerMessage->id}.";
        $this->dispatchReply($conversation, $reply, $replyToId);

        return [
            'status'                           => 'ok',
            'command'                          => 'reset',
            'executive_reset_after_message_id' => (int) $triggerMessage->id,
            'reply'                            => $reply,
        ];
    }

    /**
     * CHỨC NĂNG: Dựng prompt ngữ cảnh gọn từ lịch sử chat giữa Chủ shop và Center Agent
     * kèm cờ cho biết đã áp dụng Writing Style ghi đè ở cấp Kênh/Hội thoại hay chưa.
     *
     * @return array{prompt: string, writing_profile_applied: bool}
     */
    protected function buildExecutivePrompt(InboxConversation $conversation, InboxChannel $channel, InboxMessage $triggerMessage): array
    {
        $afterId = (int) data_get($conversation->context_json, 'executive_reset_after_message_id', 0);
        $rollingSummary = $this->windowMemory->resolveActiveRollingSummary($conversation);
        $rollingUntilId = (int) ($rollingSummary['summarized_until_message_id'] ?? 0);
        $effectiveAfterId = max($afterId, $rollingUntilId);
        $freshLimit = max(12, $this->config->rollingSummaryRecentWindow());

        /** @var Collection<int, InboxMessage> $messages */
        $messages = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->when($effectiveAfterId > 0, static fn ($q) => $q->where('id', '>', $effectiveAfterId))
            ->where('id', '<=', (int) $triggerMessage->id)
            ->orderByDesc('id')
            ->limit($freshLimit)
            ->get()
            ->reverse()
            ->values();

        // Đọc mô tả ảnh (nếu chủ shop gửi ảnh chụp bill/màn hình) qua Vision service hiện có.
        app(InboundImageVisionService::class)->enrichMessages($messages);

        $tz = $this->config->displayTimezone();
        $nowLabel = now($tz)->format('d/m/Y H:i');
        $lines = [
            "Thời gian hệ thống hiện tại ({$tz}): {$nowLabel}.",
            "Kênh Zalo tiếp nhận: {$channel->name} (#{$channel->id}).",
        ];

        $isExecutiveChannel = $this->config->isExecutiveChannel($channel);
        if ($isExecutiveChannel) {
            $personaName = $this->config->aiPersonaName($channel);
            if ($personaName !== null) {
                $lines[] = "Tên xưng hô riêng của bạn trên kênh này: **{$personaName}** (hãy dùng tên này khi cần xưng tên hoặc giới thiệu).";
            }
        }

        $writingSection = $this->resolveExecutiveWritingStyleSection($channel, $conversation, $isExecutiveChannel);
        if ($writingSection !== null) {
            $lines[] = '';
            $lines[] = $writingSection;
        }

        if ($rollingSummary !== null) {
            $summaryText = trim((string) ($rollingSummary['summary_text'] ?? ''));
            $compressedCount = (int) ($rollingSummary['summarized_messages_count'] ?? 0);
            if ($summaryText !== '') {
                $lines[] = '';
                $lines[] = "### [TÓM TẮT CUỐN CHIẾU DÀI HẠN (Từ đầu đến tin #{$rollingUntilId} — Đã nén {$compressedCount} tin cũ)]";
                $lines[] = $summaryText;
            }
        }

        $lines[] = '';
        $lines[] = 'Lịch sử trao đổi gần đây với Chủ shop:';

        foreach ($messages as $msg) {
            $role = $msg->sender_type === MessageSenderType::AiAuto->value ? 'Center Agent' : 'Chủ shop';
            $time = $msg->sent_at ? $msg->sent_at->copy()->timezone($tz)->format('d/m H:i') : '';
            $body = trim((string) ($msg->content ?? ''));
            $att = $this->windowMemory->summarizeAttachments($msg);
            if ($att !== '') {
                $body = $body !== '' ? "{$body} {$att}" : $att;
            }
            if ($body !== '') {
                $lines[] = "- [{$time}] {$role}: {$body}";
            }
        }

        $pendingDelegation = $this->activePendingDelegation($conversation);
        if ($pendingDelegation !== null) {
            $lines[] = '';
            $lines[] = '[TÁC VỤ ỦY QUYỀN ĐANG CHỜ SẾP DUYỆT GỬI]:';
            $lines[] = "- Hội thoại khách hàng mục tiêu: `target_id = {$pendingDelegation['target_id']}` (Khách: {$pendingDelegation['customer_name']}, Kênh: {$pendingDelegation['channel_name']}, Agent: {$pendingDelegation['agent_code']}" . (! empty($pendingDelegation['ai_persona_name']) ? ", Nhân vật: {$pendingDelegation['ai_persona_name']}" : '') . ').';
            if (! empty($pendingDelegation['draft_text'])) {
                $lines[] = "- Bản nháp đã soạn chờ gửi: \"{$pendingDelegation['draft_text']}\"";
            }
            $lines[] = "- Nếu tin nhắn mới nhất của Chủ shop là đồng ý/duyệt (vd: \"ok\", \"oke\", \"gửi đi\", \"duyệt\") → BẮT BUỘC gọi `studio.delegate_agent(action=\"dispatch\", agent_code=\"{$pendingDelegation['agent_code']}\", target_id={$pendingDelegation['target_id']}, mode=\"send\", confirmed=true)` (tuyệt đối KHÔNG dùng ID phòng Điều hành #{$conversation->id}).";
            $lines[] = "- Nếu bản nháp trên ô chat bị thay đổi hoặc Chủ shop yêu cầu sửa vài chữ → truyền thêm `edited_content` đúng câu cần gửi với cùng `target_id={$pendingDelegation['target_id']}`.";
        }

        $lines[] = '';
        $lines[] = 'Hãy trả lời trực tiếp tin nhắn mới nhất của Chủ shop ở cuối lịch sử trên (chỉ báo cáo khi được hỏi, dùng tool phù hợp).';

        return [
            'prompt'                  => implode("\n", $lines),
            'writing_profile_applied' => $writingSection !== null,
        ];
    }

    /**
     * CHỨC NĂNG: Tự động đồng bộ `CentralAssistantPreset` & `CentralAssistantSkill` nếu DB chưa có bản ghi,
     * trả về model `AiAgent` kèm quan hệ `provider` & `model`.
     */
    protected function ensureCenterAgentSynced(): ?AiAgent
    {
        if (! AiAgent::query()->where('code', CentralAssistantPreset::CODE)->exists()) {
            app(AgentSkillSyncService::class)->syncOne(new CentralAssistantSkill(), false);
            app(AgentPresetSyncService::class)->syncOne(new CentralAssistantPreset(), false);
        }

        return AiAgent::query()
            ->with(['provider', 'model'])
            ->where('code', CentralAssistantPreset::CODE)
            ->first();
    }

    /**
     * CHỨC NĂNG: Ưu tiên dùng Model LLM cấu hình riêng cho Center Agent trong AI Agent Studio;
     * chỉ fallback về model chat chung của OmniInbox khi Center Agent chưa chọn model khả dụng.
     *
     * @return array{provider_key: ?string, model_id: ?string}
     */
    protected function resolveCenterAgentModelTarget(?AiAgent $centerAgent): array
    {
        if ($centerAgent !== null) {
            $hasUsableModel = $centerAgent->model !== null
                && (bool) ($centerAgent->model->is_enabled ?? true)
                && (bool) ($centerAgent->model->is_available ?? true);

            if ($hasUsableModel || ($centerAgent->ai_provider_id !== null && $centerAgent->provider !== null)) {
                return ['provider_key' => null, 'model_id' => null];
            }
        }

        return $this->config->resolveAiModelTarget(analysisOnly: false);
    }

    /** CHỨC NĂNG: Nạp Writing Style riêng cho Center Agent (Cách B hoặc gắn trực tiếp trên phòng Điều hành) qua `WritingStyleProviderContract`. */
    protected function resolveExecutiveWritingStyleSection(
        InboxChannel $channel,
        InboxConversation $conversation,
        bool $isExecutiveChannel,
    ): ?string {
        if (! app()->bound(WritingStyleProviderContract::class)) {
            return null;
        }

        $profileId = $conversation->writing_profile_id
            ? (int) $conversation->writing_profile_id
            : ($isExecutiveChannel && $channel->default_writing_profile_id ? (int) $channel->default_writing_profile_id : 0);

        return $profileId > 0 ? app(WritingStyleProviderContract::class)->renderPromptSection($profileId) : null;
    }

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn có phải do chính Bot tự gửi ra (chống tự lặp) hay không.
     * INPUT: InboxMessage $message. OUTPUT: bool.
     */
    protected function isSelfBotMessage(InboxMessage $message): bool
    {
        if ($message->sender_type === MessageSenderType::AiAuto->value) {
            return true;
        }

        $payload = is_array($message->platform_payload_json) ? $message->platform_payload_json : [];

        return ($payload['sender_role'] ?? '') === 'assistant' || ! empty($payload['is_self']);
    }

    /**
     * CHỨC NĂNG: Nhận diện các bí danh `@center` / `@center agent` / `@trungtam` khi chủ shop gõ tay trong nhóm.
     * INPUT: string $content. OUTPUT: bool.
     */
    protected function mentionsCenterAlias(string $content): bool
    {
        foreach (['@center agent', '@centeragent', '@center', '@trungtam', '@trung tâm'] as $alias) {
            if (mb_stripos($content, $alias, 0, 'UTF-8') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Kiểm tra tin nhắn hiện tại có đang Reply trực tiếp một tin nhắn của AI không.
     * INPUT: InboxMessage $message. OUTPUT: bool.
     */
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
     * CHỨC NĂNG: Lưu tin nhắn phản hồi (kèm ảnh đính kèm nếu có) từ Center Agent vào DB và xếp hàng `SendOutboundMessageJob`.
     * INPUT: InboxConversation $conversation, string $replyText, ?int $replyToMessageId, ?string $aiExecutionId, array $attachments.
     * OUTPUT: InboxMessage. SIDE EFFECT: INSERT `inbox_messages`, UPDATE `inbox_conversations`, dispatch job.
     *
     * @param  list<array<string, mixed>>  $attachments
     */
    protected function dispatchReply(
        InboxConversation $conversation,
        string $replyText,
        ?int $replyToMessageId = null,
        ?string $aiExecutionId = null,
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
            'ai_execution_id'     => $aiExecutionId,
            'delivery_status'     => MessageDeliveryStatus::Pending->value,
            'sent_at'             => $now,
        ]);

        $preview = $cleanText !== ''
            ? Str::limit($cleanText, 280)
            : '[Center Agent đã gửi hình ảnh]';

        $conversation->forceFill([
            'last_message_preview' => $preview,
            'last_message_at'      => $now,
            'unread_count'         => 0,
        ])->save();

        SendOutboundMessageJob::dispatch($outbound->id);

        return $outbound;
    }

    /**
     * CHỨC NĂNG: Lưu hoặc xóa ngữ cảnh bản nháp đang chờ Chủ shop duyệt từ trace `studio.delegate_agent`,
     * giúp lượt kế tiếp Chủ shop chỉ cần nhắn ngắn ("ok"/"oke"/"gửi đi") mà không nhầm ID phòng Điều hành.
     *
     * @param  list<array<string, mixed>>  $toolTraces
     */
    protected function syncDelegationPendingContext(InboxConversation $conversation, array $toolTraces): void
    {
        if ($toolTraces === []) {
            return;
        }

        $ctx = is_array($conversation->context_json) ? $conversation->context_json : [];
        $changed = false;

        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== 'studio.delegate_agent' || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $res = is_array($trace['result_data'] ?? null) ? $trace['result_data'] : [];
            if (! ($res['ok'] ?? false)) {
                continue;
            }

            $status = (string) ($res['status'] ?? '');
            $data = is_array($res['data'] ?? null) ? $res['data'] : [];

            if (in_array($status, ['draft_ready', 'confirmation_required'], true) && ! empty($data['conversation_id'])) {
                $ctx['last_delegation_pending'] = [
                    'target_id'       => (int) $data['conversation_id'],
                    'agent_code'      => (string) ($res['agent_code'] ?? ''),
                    'customer_name'   => (string) ($data['customer_name'] ?? 'Khách hàng'),
                    'channel_name'    => (string) ($data['channel_name'] ?? ''),
                    'ai_persona_name' => $data['ai_persona_name'] ?? null,
                    'draft_text'      => (string) ($data['draft_text'] ?? ''),
                    'saved_at'        => now()->toIso8601String(),
                ];
                $changed = true;
            } elseif ($status === 'executed') {
                if (array_key_exists('last_delegation_pending', $ctx)) {
                    unset($ctx['last_delegation_pending']);
                    $changed = true;
                }
            }
        }

        if ($changed) {
            $conversation->forceFill(['context_json' => $ctx])->save();
        }
    }

    /**
     * CHỨC NĂNG: Đọc tác vụ ủy quyền đang chờ duyệt còn hiệu lực (trong 60 phút) trên phòng Điều hành.
     *
     * @return array{target_id: int, agent_code: string, customer_name: string, channel_name: string, ai_persona_name: ?string, draft_text: string}|null
     */
    protected function activePendingDelegation(InboxConversation $conversation): ?array
    {
        $pending = data_get($conversation->context_json, 'last_delegation_pending');
        if (! is_array($pending) || empty($pending['target_id'])) {
            return null;
        }

        $savedAt = isset($pending['saved_at']) ? strtotime((string) $pending['saved_at']) : false;
        if ($savedAt !== false && (time() - $savedAt) > 3600) {
            return null;
        }

        return [
            'target_id'       => (int) $pending['target_id'],
            'agent_code'      => (string) ($pending['agent_code'] ?? ''),
            'customer_name'   => (string) ($pending['customer_name'] ?? 'Khách hàng'),
            'channel_name'    => (string) ($pending['channel_name'] ?? ''),
            'ai_persona_name' => isset($pending['ai_persona_name']) ? (string) $pending['ai_persona_name'] : null,
            'draft_text'      => (string) ($pending['draft_text'] ?? ''),
        ];
    }

    /** CHỨC NĂNG: Kiểm tra và đẩy job nén cuốn chiếu dài hạn chạy nền cho phòng Điều hành (không làm chậm luồng trả lời). */
    protected function scheduleRollingSummaryIfNeeded(InboxConversation $conversation): void
    {
        try {
            app(ConversationRollingSummaryService::class)->dispatchBackgroundUpdate($conversation);
        } catch (Throwable) {
            // Bỏ qua lỗi phụ trợ để không bao giờ ảnh hưởng phản hồi chính gửi Chủ shop.
        }
    }
}
