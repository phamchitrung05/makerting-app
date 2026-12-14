<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAsset;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Ai\Memory\ConversationInsightMemory;
use Modules\OmniInbox\Ai\Memory\ConversationRollingSummaryService;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
use Modules\OmniInbox\Ai\Tools\ReplyQuoteTool;
use Modules\OmniInbox\Ai\Tools\UpdateContactInfoTool;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Jobs\TypingHeartbeatJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\Ai\Skills\VietnameseVoiceCraftSkill;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\DnaBlueprintService;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ điều phối AI 24/7 cho OmniInbox (`ConversationAiOrchestrator`).
 * =====================================================================
 *
 * Chịu trách nhiệm:
 * 1. Kiểm tra điều kiện hợp lệ (debounce_token, ai_mode, ai_paused_until).
 * 2. Giải quyết cấu hình kế thừa 3 tầng (OmniInboxSettings -> Channel -> Conversation):
 *    - `WritingProfile` mặc định -> biên dịch DNA qua `WritingProfileSnapshotService`.
 *    - `VisualStyle` mặc định -> trích xuất DNA/shots qua `VisualStyleSnapshotService`.
 *    - `ai_agent_preset_key`, `global_sales_instructions`, `max_history_messages`.
 * 3. Đồng bộ `SalesConsultantPreset` & Skills vào `AiAgentStudio`, chạy `AgentStudioRunner::runSync()`.
 * 4. Tách ảnh mockup (nếu Agent có gọi `media.generate_image`), sau đó:
 *    - `ai_draft` (hoặc quá cửa sổ 24h/48h, hoặc gọi tạo nháp tay): lưu vào
 *      `pending_ai_draft_text` + `pending_ai_draft_meta_json`.
 *    - `ai_auto` (và còn trong cửa sổ miễn phí): tạo `InboxMessage` (`sender_type = ai_auto`)
 *      và đẩy `SendOutboundMessageJob`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): inject config, drivers, AgentStudioRunner và registries/sync services.
 * - handleConversation(...): điều phối toàn bộ luồng AI cho một hội thoại.
 * - ensureAgentArtifactsSynced(): đồng bộ Skills & Preset OmniInbox vào `AiAgentStudio`.
 * - resolveWritingProfile() / resolveVisualStyle(): chọn hồ sơ khả dụng theo chuỗi kế thừa.
 * - buildPrompt(...): dựng prompt hoàn chỉnh gồm CRM, chỉ dẫn chung, DNA giọng/ảnh và lịch sử chat.
 * - extractGeneratedAttachments(array $toolTraces): trích ảnh mockup từ trace tool `media.generate_image`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$conversationId`, `$expectedDebounceToken`, `$forceDraftOnly`, `$initiatorUserId`.
 * - OUTPUT: mảng trạng thái (`skipped` | `auto_sent` | `draft_saved`) kèm execution/ai_run metadata.
 * =====================================================================
 */
class ConversationAiOrchestrator
{
    /**
     * CHỨC NĂNG: Khởi tạo orchestrator với các service cấu hình, driver, AiAgentStudio và tầng Ai\Memory.
     * INPUT: OmniInboxConfigService, InboxDriverManager, AgentStudioRunner, AgentPresetRegistry,
     *        AgentPresetSyncService, AgentSkillRegistryContract, AgentSkillSyncService,
     *        ConversationWindowMemory, ConversationInsightMemory, AgentMemoryAssembler.
     * OUTPUT: instance ConversationAiOrchestrator.
     */
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly InboxDriverManager $drivers,
        protected readonly AgentStudioRunner $runner,
        protected readonly AgentPresetRegistry $presetRegistry,
        protected readonly AgentPresetSyncService $presetSync,
        protected readonly AgentSkillRegistryContract $skillRegistry,
        protected readonly AgentSkillSyncService $skillSync,
        protected readonly ConversationWindowMemory $windowMemory,
        protected readonly ConversationInsightMemory $insightMemory,
        protected readonly AgentMemoryAssembler $memoryAssembler,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Điều phối chạy AI Agent cho hội thoại — lưu nháp hoặc gửi tự động.
     * =====================================================================
     *
     * INPUT:
     * - $conversationId: int ID cuộc hội thoại.
     * - $expectedDebounceToken: ?string token chống chạy trùng từ `ProcessInboundDebounceJob`.
     * - $forceDraftOnly: bool (true khi nhân viên bấm tạo nháp thủ công -> bỏ qua pause/takeover).
     * - $initiatorUserId: ?int ID nhân viên kích hoạt (fallback sang `assigned_user_id`/`created_by`).
     *
     * OUTPUT:
     * - array<string, mixed>: `{status: 'skipped'|'auto_sent'|'draft_saved', ...}`.
     *
     * SIDE EFFECT:
     * - Gọi LLM qua `AgentStudioRunner::runSync()`.
     * - Nếu `auto_sent`: INSERT `InboxMessage` (`ai_auto`), xóa nháp cũ, dispatch `SendOutboundMessageJob`.
     * - Nếu `draft_saved`: UPDATE `pending_ai_draft_text` và `pending_ai_draft_meta_json`.
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    public function handleConversation(
        int $conversationId,
        ?string $expectedDebounceToken = null,
        bool $forceDraftOnly = false,
        ?int $initiatorUserId = null,
        bool $analysisOnly = false,
    ): array {
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact', 'tags'])
            ->find($conversationId);

        if ($conversation === null || $conversation->channel === null) {
            return ['status' => 'skipped', 'reason' => 'conversation_not_found'];
        }

        /** @var InboxChannel $channel */
        $channel = $conversation->channel;

        if ($channel->status !== ChannelStatus::Active->value) {
            return ['status' => 'skipped', 'reason' => 'channel_inactive'];
        }

        if ($expectedDebounceToken !== null && $conversation->debounce_token !== $expectedDebounceToken) {
            return ['status' => 'skipped', 'reason' => 'debounce_superseded'];
        }

        if (! $forceDraftOnly && ! $analysisOnly) {
            if ($conversation->ai_mode === ConversationAiMode::HumanTakeover->value) {
                return ['status' => 'skipped', 'reason' => 'human_takeover'];
            }

            if ($conversation->ai_paused_until !== null && $conversation->ai_paused_until->isFuture()) {
                return ['status' => 'skipped', 'reason' => 'ai_paused'];
            }
        }

        $this->ensureAgentArtifactsSynced();

        $writingProfile = $this->resolveWritingProfile($channel, $conversation);
        $writingSnapshot = null;
        if ($writingProfile !== null) {
            try {
                $writingSnapshot = app(WritingProfileSnapshotService::class)->snapshot($writingProfile);
            } catch (Throwable) {
                $writingSnapshot = null;
            }
        }
        $visualStyle = $this->resolveVisualStyle($channel, $conversation);
        $autoImageAllowed = ! $analysisOnly && $this->config->autoGenerateImageEnabled($channel);
        $presetCode = $this->config->agentPresetKey($channel);

        $windowBundle = $this->resolveOfflineWindow($conversation);
        // Chặng 1 (Vision): Đọc mô tả ảnh thật chưa được phân tích (bao gồm cả ảnh gốc được Reply/Quote ngoài cửa sổ) và cache vào `attachments_json`.
        $visionCandidates = $windowBundle['all']
            ->merge($windowBundle['quoted'] ?? collect())
            ->unique('id')
            ->values();
        app(InboundImageVisionService::class)->enrichMessages($visionCandidates);

        // Mốc kiểm tra A2.1 (sau Vision, trước LLM): nếu khách vừa nhắn thêm hoặc chủ shop vừa vào chat -> dừng sớm tiết kiệm 100% token LLM.
        if ($this->config->doubleCheckAfterLlm()) {
            $afterVision = $conversation->fresh();
            if ($afterVision === null) {
                return ['status' => 'skipped', 'reason' => 'conversation_not_found'];
            }
            if ($expectedDebounceToken !== null && $afterVision->debounce_token !== $expectedDebounceToken) {
                return ['status' => 'skipped', 'reason' => 'debounce_superseded_after_vision'];
            }
            if (! $forceDraftOnly && ! $analysisOnly) {
                if (
                    $afterVision->ai_mode === ConversationAiMode::HumanTakeover->value
                    || ($afterVision->ai_paused_until !== null && $afterVision->ai_paused_until->isFuture())
                ) {
                    return ['status' => 'skipped', 'reason' => 'human_intervened_after_vision'];
                }
            }
        }

        $prompt = $this->buildPrompt(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
            windowBundle: $windowBundle,
            analysisOnly: $analysisOnly,
            writingSnapshot: $writingSnapshot,
        );

        $actingUserId = $initiatorUserId ?? $conversation->assigned_user_id ?? $channel->created_by;
        $textModelTarget = $this->config->resolveAiModelTarget(analysisOnly: $analysisOnly);
        $imageModelTarget = ! $analysisOnly
            ? $this->config->resolveImageAiModelTarget()
            : ['model_db_id' => null, 'provider_key' => null, 'model_id' => null];

        $context = new AgentExecutionContext(
            userId: $actingUserId ? (int) $actingUserId : null,
            channelGroupId: $channel->channel_group_id ? (int) $channel->channel_group_id : null,
            conversationId: null,
            variables: array_filter([
                'inbox_conversation_id'    => $conversation->id,
                'inbox_channel_id'         => $channel->id,
                'writing_profile_id'       => $writingProfile?->id,
                'visual_style_id'          => $visualStyle?->id,
                'ai_auto_generate_image'   => $autoImageAllowed,
                'preferred_image_folder'   => 'omni-inbox',
                'preferred_image_provider' => $imageModelTarget['provider_key'],
                'preferred_image_model'    => $imageModelTarget['model_id'],
                'analysis_only'            => $analysisOnly,
                'is_training_room'         => (bool) ($conversation->is_training ?? false),
            ], static fn ($v): bool => $v !== null),
        );

        $replyWindowOpen = true;
        $replyWindowReason = null;
        $driver = $this->drivers->supports((string) $channel->platform)
            ? $this->drivers->forChannel($channel)
            : null;

        if ($driver !== null) {
            $window = $driver->checkReplyWindow($channel, $conversation);
            $replyWindowOpen = $window->canSendFreeReply;
            $replyWindowReason = $window->reason;
        }

        $aiTimeoutSeconds = $this->config->aiTimeoutSeconds();
        $shouldShowTyping = ! $analysisOnly
            && ! $forceDraftOnly
            && $conversation->ai_mode === ConversationAiMode::AiAuto->value
            && $replyWindowOpen
            && $driver instanceof TypingIndicatorDriverContract;

        // Bật và duy trì bong bóng 3 chấm (`typing_on`) liên tục cho tới khi AI trả lời xong.
        $typingState = $shouldShowTyping
            ? $this->startContinuousTyping($channel, $conversation, $driver, $aiTimeoutSeconds)
            : ['active' => false, 'token' => null];

        $operation = match (true) {
            $analysisOnly   => 'inbox_ai_insights',
            $forceDraftOnly => 'inbox_manual_draft',
            default         => 'inbox_auto_consult',
        };

        try {
            $result = $this->runner->runSync(new AgentRunInputDto(
                agentCodeOrId: $presetCode,
                prompt: $prompt,
                context: $context,
                overrideProviderKey: $textModelTarget['provider_key'],
                overrideModelId: $textModelTarget['model_id'],
                timeout: $aiTimeoutSeconds,
                operation: $operation,
            ));
        } catch (Throwable $e) {
            $this->stopContinuousTyping($channel, $conversation, $driver, $typingState, sendTypingOff: true);
            throw $e;
        }

        // Mốc kiểm tra A2.2 (sau LLM, trước khi lưu/gửi tin): chặn tuyệt đối việc gửi câu trả lời lỗi thời hoặc cướp lời chủ shop.
        if ($this->config->doubleCheckAfterLlm()) {
            $latest = $conversation->fresh();
            if ($latest === null) {
                $this->stopContinuousTyping($channel, $conversation, $driver, $typingState, sendTypingOff: true);

                return ['status' => 'skipped', 'reason' => 'conversation_not_found'];
            }
            if ($expectedDebounceToken !== null && $latest->debounce_token !== $expectedDebounceToken) {
                $this->stopContinuousTyping(
                    $channel,
                    $conversation,
                    $driver,
                    $typingState,
                    sendTypingOff: $this->config->singleWorkerPerConversation(),
                );

                return ['status' => 'skipped', 'reason' => 'debounce_superseded_after_llm'];
            }
            if (! $forceDraftOnly && ! $analysisOnly) {
                if (
                    $latest->ai_mode === ConversationAiMode::HumanTakeover->value
                    || ($latest->ai_paused_until !== null && $latest->ai_paused_until->isFuture())
                ) {
                    $this->stopContinuousTyping($channel, $conversation, $driver, $typingState, sendTypingOff: true);

                    return ['status' => 'skipped', 'reason' => 'human_intervened_after_llm'];
                }
            }
        }

        $parsed = $this->parseAgentOutput($result, $analysisOnly);
        $replyText = $parsed['reply_text'];
        $insightsUpdates = $this->buildInsightPersistenceAttributes(
            conversation: $conversation,
            parsed: $parsed,
            windowMeta: $windowBundle['meta'],
            result: $result,
        );

        if ($analysisOnly) {
            if ($insightsUpdates !== []) {
                $conversation->forceFill($insightsUpdates)->save();
            }

            ConversationUpdated::dispatch($conversation, null, 'ai_insights_updated');
            $this->scheduleRollingSummaryIfNeeded($conversation);

            return [
                'status'       => 'insights_updated',
                'insights'     => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
                'execution_id' => $result->executionId,
                'ai_run_id'    => $result->aiRunId,
            ];
        }

        $attachments = $this->extractGeneratedAttachments($result->toolTraces);
        $replyQuotesByBubble = $this->extractReplyQuotes($result->toolTraces, $conversation->id);
        if ($attachments !== []) {
            $mediaService = app(ConversationMediaService::class);
            foreach ($attachments as $att) {
                if (! empty($att['media_asset_id'])) {
                    $mediaService->attachAsset($conversation, (int) $att['media_asset_id'], 'ai_design');
                }
            }
        }

        $shouldAutoSend = ! $forceDraftOnly
            && $conversation->ai_mode === ConversationAiMode::AiAuto->value
            && $replyWindowOpen
            && ($replyText !== '' || $attachments !== []);

        if ($shouldAutoSend) {
            // Dừng heartbeat trên Laravel (không gửi typing_off để tránh thừa request trước khi tin 1 gửi đi).
            $this->stopContinuousTyping($channel, $conversation, $driver, $typingState, sendTypingOff: false);

            $splitPolicy = $this->resolveBubbleSplitPolicy($channel, $writingSnapshot);
            $bubbles = ($replyText !== '' && $splitPolicy['enabled'])
                ? $this->splitReplyIntoBubbles(
                    replyText: $replyText,
                    maxBubbles: $splitPolicy['max_bubbles'],
                    minTotalChars: $splitPolicy['min_total_chars'],
                    minBubbleChars: $splitPolicy['min_bubble_chars'],
                )
                : [$replyText];

            if ($bubbles === []) {
                $bubbles = [''];
            }

            // Chỉ gắn @TênKhách cho bong bóng đầu tiên trong Nhóm Zalo để tránh ping lặp lại ở tin 2–3.
            $firstMentionBundle = $this->resolveGroupReplyMention($channel, $conversation, $windowBundle, $bubbles[0]);
            $bubbles[0] = $firstMentionBundle['reply_text'];
            $firstBubbleMentions = $firstMentionBundle['mentions'];

            $now = now();
            $lastIdx = count($bubbles) - 1;
            /** @var list<InboxMessage> $outboundMessages */
            $outboundMessages = [];

            foreach ($bubbles as $idx => $bubbleText) {
                $bubbleAttachments = ($idx === $lastIdx) ? $attachments : [];
                $bubbleMentions = ($idx === 0) ? $firstBubbleMentions : [];
                $bubbleReplyToId = $replyQuotesByBubble[$idx] ?? null;
                if ($bubbleReplyToId === null && $idx === 0 && count($bubbles) === 1 && $replyQuotesByBubble !== []) {
                    $bubbleReplyToId = reset($replyQuotesByBubble) ?: null;
                }
                $bubbleMessageType = ($bubbleAttachments !== [] && $bubbleText === '')
                    ? MessageType::Image->value
                    : MessageType::Text->value;
                $bubbleSentAt = $now->copy()->addSeconds($idx * 2);

                /** @var InboxMessage $outbound */
                $outbound = InboxMessage::query()->create([
                    'conversation_id'       => $conversation->id,
                    'direction'             => MessageDirection::Outbound->value,
                    'sender_type'           => MessageSenderType::AiAuto->value,
                    'reply_to_message_id'   => $bubbleReplyToId,
                    'message_type'          => $bubbleMessageType,
                    'content'               => $bubbleText !== '' ? $bubbleText : null,
                    'attachments_json'      => $bubbleAttachments !== [] ? $bubbleAttachments : null,
                    'platform_payload_json' => $bubbleMentions !== [] ? ['mentions' => $bubbleMentions] : null,
                    'delivery_status'       => MessageDeliveryStatus::Pending->value,
                    'ai_run_id'             => $result->aiRunId,
                    'ai_suggested_content'  => $bubbleText !== '' ? $bubbleText : null,
                    'sent_at'               => $bubbleSentAt,
                ]);

                $outboundMessages[] = $outbound;
            }

            $lastOutbound = $outboundMessages[$lastIdx];
            $preview = ($lastOutbound->content !== null && trim((string) $lastOutbound->content) !== '')
                ? Str::limit((string) $lastOutbound->content, 280)
                : '[AI đã gửi hình ảnh]';

            // Không xóa `unread_count` hay đẩy `staff_last_seen_message_id` khi AI Auto tự trả lời
            // để nhân viên quay lại vẫn thấy đoạn trao đổi giữa khách và AI là phần chưa xem.
            $conversation->forceFill(array_merge([
                'pending_ai_draft_text'      => null,
                'pending_ai_draft_meta_json' => null,
                'last_message_preview'       => $preview,
                'last_message_at'            => $lastOutbound->sent_at ?? $now,
            ], $insightsUpdates))->save();

            if (count($outboundMessages) === 1) {
                SendOutboundMessageJob::dispatch(
                    $outboundMessages[0]->id,
                    platformOptions: $firstBubbleMentions !== [] ? ['mentions' => $firstBubbleMentions] : [],
                );
            } else {
                $chain = [];
                foreach ($outboundMessages as $idx => $msg) {
                    $job = new SendOutboundMessageJob(
                        messageId: $msg->id,
                        platformOptions: ($idx === 0 && $firstBubbleMentions !== []) ? ['mentions' => $firstBubbleMentions] : [],
                        sendTypingBefore: false,
                        sendTypingAfter: $idx < $lastIdx,
                    );
                    if ($idx > 0) {
                        $job->delay(2);
                    }
                    $chain[] = $job;
                }

                Bus::chain($chain)
                    ->onQueue((string) config('omniinbox.queues.outbound', 'inbox-outbound'))
                    ->dispatch();
            }

            foreach ($outboundMessages as $msg) {
                ConversationUpdated::dispatch($conversation, $msg, 'ai_auto_queued');
            }

            $this->scheduleRollingSummaryIfNeeded($conversation);

            return [
                'status'       => 'auto_sent',
                'message_id'   => $outboundMessages[0]->id,
                'message_ids'  => array_map(static fn (InboxMessage $m): int => $m->id, $outboundMessages),
                'execution_id' => $result->executionId,
                'ai_run_id'    => $result->aiRunId,
                'attachments'  => $attachments,
                'insights'     => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
            ];
        }

        // Không tự gửi tin (rơi về nháp hoặc rỗng) -> dừng giữ nhịp typing_on ngay lập tức.
        $this->stopContinuousTyping($channel, $conversation, $driver, $typingState, sendTypingOff: true);

        if (($parsed['malformed_json_blocked'] ?? false) === true && $replyText === '' && $attachments === []) {
            if ($insightsUpdates !== []) {
                $conversation->forceFill($insightsUpdates)->save();
            }

            return [
                'status'       => 'skipped',
                'reason'       => 'malformed_structured_output',
                'execution_id' => $result->executionId,
                'ai_run_id'    => $result->aiRunId,
                'insights'     => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
            ];
        }

        $draftMeta = [
            'generated_at'         => now()->toIso8601String(),
            'agent_code'           => $result->agentCode,
            'execution_id'         => $result->executionId,
            'ai_run_id'            => $result->aiRunId,
            'writing_profile_id'   => $writingProfile?->id,
            'writing_profile_name' => $writingProfile?->name,
            'visual_style_id'      => $visualStyle?->id,
            'visual_style_name'    => $visualStyle?->name,
            'attachments'          => $attachments,
            'reply_to_message_id'  => $replyQuotesByBubble[0] ?? ($replyQuotesByBubble !== [] ? reset($replyQuotesByBubble) : null),
            'outside_reply_window' => ! $replyWindowOpen,
            'reply_window_reason'  => $replyWindowReason,
        ];

        $conversation->forceFill(array_merge([
            'pending_ai_draft_text'      => $replyText,
            'pending_ai_draft_meta_json' => $draftMeta,
        ], $insightsUpdates))->save();

        ConversationUpdated::dispatch($conversation, null, 'ai_draft_saved');
        $this->scheduleRollingSummaryIfNeeded($conversation);

        return [
            'status'       => 'draft_saved',
            'draft_text'   => $replyText,
            'draft_meta'   => $draftMeta,
            'execution_id' => $result->executionId,
            'ai_run_id'    => $result->aiRunId,
            'insights'     => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
        ];
    }

    /**
     * CHỨC NĂNG: Đảm bảo Skills và Preset của OmniInbox đã được đồng bộ vào `AiAgentStudio`.
     * INPUT: không. OUTPUT: void. SIDE EFFECT: gọi `syncOne(..., false)` cho skill và preset.
     */
    protected function ensureAgentArtifactsSynced(): void
    {
        foreach ([SalesConsultationSkill::CODE, VietnameseVoiceCraftSkill::CODE] as $skillCode) {
            $skill = $this->skillRegistry->get($skillCode);
            if ($skill !== null) {
                $this->skillSync->syncOne($skill, false);
            }
        }

        $preset = $this->presetRegistry->get(SalesConsultantPreset::CODE);
        if ($preset !== null) {
            $agent = $this->presetSync->syncOne($preset, false);
            $dirty = false;

            $requiredTools = array_filter([
                class_exists(UpdateContactInfoTool::class) ? UpdateContactInfoTool::KEY : null,
                class_exists(ReplyQuoteTool::class) ? ReplyQuoteTool::KEY : null,
            ]);
            if ($requiredTools !== []) {
                $tools = is_array($agent->enabled_tools_json) ? $agent->enabled_tools_json : [];
                foreach ($requiredTools as $toolKey) {
                    if (! in_array($toolKey, $tools, true)) {
                        $tools[] = $toolKey;
                        $dirty = true;
                    }
                }
                if ($dirty) {
                    $agent->enabled_tools_json = array_values(array_unique($tools));
                }
            }

            // Tự nâng cấp schema Structured Output + max_tokens trên DB cũ khi chưa có `stage_updates`
            $currentSchema = is_array($agent->output_schema_json) ? $agent->output_schema_json : [];
            if (! isset($currentSchema['properties']['stage_updates'])) {
                $def = $preset->definition();
                $agent->output_schema_json = $def['output_schema_json'] ?? SalesConsultantPreset::structuredOutputSchema();
                if ((int) ($agent->max_tokens ?? 0) < 2048) {
                    $agent->max_tokens = 2048;
                }
                if (is_string($agent->system_prompt)
                    && str_contains($agent->system_prompt, 'Chỉ trả về **đúng nội dung tin nhắn gửi tới khách hàng**')) {
                    $agent->system_prompt = (string) ($def['system_prompt'] ?? $agent->system_prompt);
                }
                $dirty = true;
            }

            if ($dirty) {
                $agent->save();
            }
        }
    }

    /**
     * CHỨC NĂNG: Tìm `WritingProfile` đang khả dụng (`isUsable()`) theo cấu hình kế thừa 3 tầng.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ?WritingProfile.
     */
    protected function resolveWritingProfile(InboxChannel $channel, InboxConversation $conversation): ?WritingProfile
    {
        if (! class_exists(WritingProfile::class)) {
            return null;
        }

        $id = $this->config->defaultWritingProfileId($channel, $conversation);
        if ($id === null) {
            return null;
        }

        $profile = WritingProfile::query()->find($id);
        if ($profile === null || ! $profile->isUsable()) {
            return null;
        }

        return $profile;
    }

    /**
     * CHỨC NĂNG: Tìm `VisualStyle` đang khả dụng (`isUsable()`) theo cấu hình kế thừa 3 tầng.
     * INPUT: InboxChannel $channel, InboxConversation $conversation. OUTPUT: ?VisualStyle.
     */
    protected function resolveVisualStyle(InboxChannel $channel, InboxConversation $conversation): ?VisualStyle
    {
        if (! class_exists(VisualStyle::class)) {
            return null;
        }

        $id = $this->config->defaultVisualStyleId($channel, $conversation);
        if ($id === null) {
            return null;
        }

        $style = VisualStyle::query()->find($id);
        if ($style === null || ! $style->isUsable()) {
            return null;
        }

        return $style;
    }

    /**
     * CHỨC NĂNG: Ủy quyền cho `ConversationWindowMemory::resolve()` tách lịch sử thành 2 vùng trước/sau dấu kẹp.
     * INPUT: InboxConversation $conversation.
     * OUTPUT: array{seen: Collection, unseen: Collection, all: Collection, meta: array<string, mixed>}.
     *
     * @return array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}
     */
    protected function resolveOfflineWindow(InboxConversation $conversation): array
    {
        return $this->windowMemory->resolve($conversation);
    }

    /**
     * CHỨC NĂNG: Ủy quyền cho `AgentMemoryAssembler::buildPrompt()` tổng hợp prompt 6 phần cho Agent.
     *
     * @param  array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}  $windowBundle
     */
    protected function buildPrompt(
        InboxChannel $channel,
        InboxConversation $conversation,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        array $windowBundle,
        bool $analysisOnly = false,
        ?WritingProfileSnapshotDto $writingSnapshot = null,
    ): string {
        return $this->memoryAssembler->buildPrompt(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
            windowBundle: $windowBundle,
            analysisOnly: $analysisOnly,
            writingSnapshot: $writingSnapshot,
        );
    }

    /**
     * CHỨC NĂNG: Giải mã đầu ra Structured Output từ Agent (có phục hồi `reply_text` khi JSON cụt đuôi
     * và chốt chặn tuyệt đối không để rò rỉ chuỗi JSON nội bộ ra tin nhắn/nháp).
     * INPUT: AgentRunResultDto $result, bool $analysisOnly.
     * OUTPUT: array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array<string, string>>, structured: bool, malformed_json_blocked: bool}.
     *
     * @return array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool, malformed_json_blocked: bool}
     */
    protected function parseAgentOutput(AgentRunResultDto $result, bool $analysisOnly): array
    {
        $data = is_array($result->structuredData) && $result->structuredData !== []
            ? $result->structuredData
            : $this->tryDecodeJsonText($result->text);

        if (! is_array($data)) {
            if ($this->looksLikeStructuredPayload($result->text)) {
                return $this->recoverFromMalformedStructuredJson($result, $analysisOnly);
            }

            return [
                'reply_text'             => $analysisOnly ? '' : trim($result->text),
                'summary'                => $analysisOnly ? trim($result->text) : '',
                'stage_updates'          => [],
                'next_actions'           => [],
                'structured'             => false,
                'malformed_json_blocked' => false,
            ];
        }

        $replyText = trim((string) ($data['reply_text'] ?? ''));
        if (
            ! $analysisOnly
            && $replyText === ''
            && ! array_key_exists('reply_text', $data)
            && ! $this->looksLikeStructuredPayload($result->text)
        ) {
            $replyText = trim($result->text);
        }

        // Chốt chặn bổ sung: nếu chính giá trị `reply_text` lại bọc thêm chuỗi JSON schema nội bộ thì bóc tiếp hoặc chặn.
        if (! $analysisOnly && $replyText !== '' && $this->looksLikeStructuredPayload($replyText)) {
            $nested = $this->tryDecodeJsonText($replyText);
            if (is_array($nested) && isset($nested['reply_text']) && is_string($nested['reply_text'])) {
                $replyText = trim($nested['reply_text']);
            } else {
                $recovered = $this->extractJsonStringField($replyText, 'reply_text');
                $replyText = $recovered !== null ? trim($recovered) : '';
            }
        }

        $summary = trim((string) ($data['summary'] ?? ''));

        $stageUpdates = [];
        if (is_array($data['stage_updates'] ?? null)) {
            foreach (ConversationWorkChecklistService::stageKeys() as $key) {
                if (array_key_exists($key, $data['stage_updates'])) {
                    $stageUpdates[$key] = (bool) $data['stage_updates'][$key];
                }
            }
        }

        $nextActions = [];
        $validStages = ConversationWorkChecklistService::stageKeys();
        if (is_array($data['next_actions'] ?? null)) {
            foreach ($data['next_actions'] as $item) {
                if (is_string($item) && trim($item) !== '') {
                    $nextActions[] = [
                        'title'     => Str::limit(trim($item), 240, ''),
                        'stage_key' => ConversationWorkChecklistService::STAGE_CONSULT_CLOSE,
                        'category'  => 'sales',
                        'priority'  => 'normal',
                    ];
                    continue;
                }

                if (! is_array($item)) {
                    continue;
                }

                $title = trim((string) ($item['title'] ?? ''));
                if ($title === '') {
                    continue;
                }

                $stageKey = (string) ($item['stage_key'] ?? ConversationWorkChecklistService::STAGE_CONSULT_CLOSE);
                if (! in_array($stageKey, $validStages, true)) {
                    $stageKey = ConversationWorkChecklistService::STAGE_CONSULT_CLOSE;
                }

                $category = (string) ($item['category'] ?? 'sales');
                if (! in_array($category, ['sales', 'crm', 'ops'], true)) {
                    $category = 'sales';
                }

                $priority = (string) ($item['priority'] ?? 'normal');
                if (! in_array($priority, ['high', 'normal'], true)) {
                    $priority = 'normal';
                }

                $nextActions[] = [
                    'title'     => Str::limit($title, 240, ''),
                    'stage_key' => $stageKey,
                    'category'  => $category,
                    'priority'  => $priority,
                ];

                if (count($nextActions) >= 4) {
                    break;
                }
            }
        }

        return [
            'reply_text'             => $analysisOnly ? '' : $replyText,
            'summary'                => $summary,
            'stage_updates'          => $stageUpdates,
            'next_actions'           => $nextActions,
            'structured'             => true,
            'malformed_json_blocked' => false,
        ];
    }

    /**
     * CHỨC NĂNG: Nhận diện văn bản mang dấu hiệu payload JSON Structured Output nội bộ
     * (bắt đầu bằng `{`, bọc ` ```json `, hoặc chứa các khóa schema `reply_text`/`next_actions`/`stage_updates`).
     * INPUT: string $text. OUTPUT: bool.
     */
    protected function looksLikeStructuredPayload(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return false;
        }

        if (str_starts_with($trimmed, '{') || preg_match('/^```(?:json)?\s*\{/i', $trimmed) === 1) {
            return true;
        }

        if (preg_match('/```(?:json)?\s*\{/i', $trimmed) === 1) {
            return true;
        }

        return preg_match('/"(?:reply_text|next_actions|stage_updates)"\s*:/u', $trimmed) === 1;
    }

    /**
     * CHỨC NĂNG: Phục hồi an toàn `reply_text` và `summary` khi LLM/proxy trả JSON lỗi cú pháp hoặc cụt đuôi;
     * tuyệt đối không fallback trả nguyên chuỗi JSON thô ra ngoài nếu không trích được câu trả lời sạch.
     * INPUT: AgentRunResultDto $result, bool $analysisOnly.
     * OUTPUT: array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool, malformed_json_blocked: bool}.
     * SIDE EFFECT: ghi `Log::warning` khi phát hiện JSON hỏng từ LLM/proxy.
     *
     * @return array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool, malformed_json_blocked: bool}
     */
    protected function recoverFromMalformedStructuredJson(AgentRunResultDto $result, bool $analysisOnly): array
    {
        $raw = trim($result->text);
        $recoveredReply = $this->extractJsonStringField($raw, 'reply_text');
        $recoveredSummary = $this->extractJsonStringField($raw, 'summary');

        // Nếu model viết lời trả lời thuần ở đầu rồi kẹp block ```json bị cụt ở cuối mà chưa trích được reply_text.
        if (($recoveredReply === null || trim($recoveredReply) === '') && preg_match('/^(.*?)\s*```(?:json)?\s*\{/si', $raw, $leadMatch) === 1) {
            $leadingProse = trim((string) ($leadMatch[1] ?? ''));
            if ($leadingProse !== '' && ! $this->looksLikeStructuredPayload($leadingProse)) {
                $recoveredReply = $leadingProse;
            }
        }

        $cleanReply = $analysisOnly ? '' : trim((string) ($recoveredReply ?? ''));
        $cleanSummary = trim((string) ($recoveredSummary ?? ''));

        Log::warning('OmniInbox: detected malformed structured JSON output from LLM', [
            'execution_id'      => $result->executionId,
            'ai_run_id'         => $result->aiRunId,
            'agent_code'        => $result->agentCode,
            'analysis_only'     => $analysisOnly,
            'recovered_reply'   => $cleanReply !== '',
            'recovered_summary' => $cleanSummary !== '',
            'raw_length'        => mb_strlen($raw),
        ]);

        return [
            'reply_text'             => $cleanReply,
            'summary'                => $cleanSummary,
            'stage_updates'          => [],
            'next_actions'           => [],
            'structured'             => false,
            'malformed_json_blocked' => $cleanReply === '',
        ];
    }

    /**
     * CHỨC NĂNG: Trích xuất và giải mã an toàn giá trị chuỗi của 1 khóa JSON (hỗ trợ escape `\"`, `\n`, `\uXXXX`)
     * ngay cả khi toàn bộ chuỗi JSON phía sau bị lỗi cú pháp hoặc cắt cụt.
     * INPUT: string $text, string $fieldKey. OUTPUT: ?string.
     */
    protected function extractJsonStringField(string $text, string $fieldKey): ?string
    {
        $pattern = '/"' . preg_quote($fieldKey, '/') . '"\s*:\s*"((?:[^"\\\\]|\\\\.)*)"/su';
        if (preg_match($pattern, $text, $match) !== 1) {
            return null;
        }

        $decoded = json_decode('"' . $match[1] . '"', true);

        return is_string($decoded) ? $decoded : null;
    }

    /**
     * CHỨC NĂNG: Thử giải mã chuỗi JSON (kể cả khi bọc trong fenced markdown ```json ... ```).
     * INPUT: string $text. OUTPUT: ?array<string, mixed>.
     *
     * @return array<string, mixed>|null
     */
    protected function tryDecodeJsonText(string $text): ?array
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/```(?:json)?\s*(\{.*\})\s*```/s', $trimmed, $m) === 1) {
            $trimmed = trim($m[1]);
        }

        if (! str_starts_with($trimmed, '{')) {
            return null;
        }

        $decoded = json_decode($trimmed, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * CHỨC NĂNG: Ủy quyền cho `ConversationInsightMemory::buildPersistenceAttributes()` dựng mảng cột lưu DB.
     *
     * @param  array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array<string, string>>, structured: bool}  $parsed
     * @param  array<string, mixed>  $windowMeta
     * @return array<string, mixed>
     */
    protected function buildInsightPersistenceAttributes(
        InboxConversation $conversation,
        array $parsed,
        array $windowMeta,
        AgentRunResultDto $result,
    ): array {
        return $this->insightMemory->buildPersistenceAttributes(
            conversation: $conversation,
            parsed: $parsed,
            windowMeta: $windowMeta,
            result: $result,
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trích xuất danh sách ảnh/tệp mockup từ trace gọi tool `media.generate_image`.
     * =====================================================================
     *
     * INPUT:
     * - $toolTraces: list<array<string, mixed>> danh sách trace tool từ `AgentStudioRunner`.
     *
     * OUTPUT:
     * - list<array<string, mixed>>: mảng attachment `{type, media_asset_id?, url, name?, mime?}`.
     * =====================================================================
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return list<array<string, mixed>>
     */
    protected function extractGeneratedAttachments(array $toolTraces): array
    {
        $attachments = [];
        $seenAssetIds = [];
        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== 'media.generate_image' || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            $mediaAssetId = is_array($decoded) && isset($decoded['media_asset_id'])
                ? (int) $decoded['media_asset_id']
                : null;
            if ($mediaAssetId === null && preg_match('/"media_asset_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $mediaAssetId = (int) $m[1];
            }

            $url = is_array($decoded) && isset($decoded['url']) ? trim((string) $decoded['url']) : '';

            if ($mediaAssetId) {
                if (isset($seenAssetIds[$mediaAssetId])) {
                    continue;
                }
                $seenAssetIds[$mediaAssetId] = true;

                if (class_exists(MediaAsset::class)) {
                    $asset = MediaAsset::query()->find($mediaAssetId);
                    if ($asset !== null) {
                        $dto = MediaItemDto::fromModel($asset);
                        $attachments[] = [
                            'type'           => $dto->kind === MediaAsset::KIND_IMAGE ? 'image' : 'file',
                            'media_asset_id' => $dto->id,
                            'url'            => $dto->url,
                            'name'           => $dto->title,
                            'mime'           => $dto->mime,
                        ];
                        continue;
                    }
                }
            }

            if ($url !== '') {
                $attachments[] = [
                    'type' => 'image',
                    'url'  => $url,
                ];
            }
        }

        return $attachments;
    }

    /**
     * CHỨC NĂNG: Trích xuất danh sách `reply_to_message_id` theo từng bong bóng (0-based index)
     * từ các lần AI gọi tool `omni_inbox.reply_quote` trong `toolTraces`.
     * INPUT: list<array<string, mixed>> $toolTraces, int $conversationId.
     * OUTPUT: array<int, int> (map `bubbleZeroIndex => reply_to_message_id` hợp lệ thuộc đúng hội thoại).
     *
     * @param  list<array<string, mixed>>  $toolTraces
     * @return array<int, int>
     */
    protected function extractReplyQuotes(array $toolTraces, int $conversationId): array
    {
        $rawQuotes = [];
        foreach ($toolTraces as $trace) {
            if (($trace['tool_key'] ?? '') !== ReplyQuoteTool::KEY || ($trace['status'] ?? '') !== 'ok') {
                continue;
            }

            $rawPreview = (string) ($trace['result_preview'] ?? '');
            $decoded = is_array($trace['result_data'] ?? null)
                ? $trace['result_data']
                : json_decode($rawPreview, true);

            if (is_array($decoded) && array_key_exists('ok', $decoded) && ! $decoded['ok']) {
                continue;
            }

            $replyToId = is_array($decoded) && isset($decoded['reply_to_message_id']) && is_numeric($decoded['reply_to_message_id'])
                ? (int) $decoded['reply_to_message_id']
                : null;
            if ($replyToId === null && preg_match('/"reply_to_message_id"\s*:\s*(\d+)/', $rawPreview, $m)) {
                $replyToId = (int) $m[1];
            }
            if ($replyToId === null || $replyToId <= 0) {
                continue;
            }

            $bubbleIndex = is_array($decoded) && isset($decoded['bubble_index']) && is_numeric($decoded['bubble_index'])
                ? max(1, min(3, (int) $decoded['bubble_index']))
                : 1;
            if (! is_array($decoded) && preg_match('/"bubble_index"\s*:\s*(\d+)/', $rawPreview, $bm)) {
                $bubbleIndex = max(1, min(3, (int) $bm[1]));
            }

            $rawQuotes[$bubbleIndex - 1] = $replyToId;
        }

        if ($rawQuotes === []) {
            return [];
        }

        $validIds = InboxMessage::query()
            ->where('conversation_id', $conversationId)
            ->whereIn('id', array_values(array_unique($rawQuotes)))
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $validMap = array_flip($validIds);
        $verified = [];
        foreach ($rawQuotes as $bubbleIdx => $msgId) {
            if (isset($validMap[$msgId])) {
                $verified[$bubbleIdx] = $msgId;
            }
        }

        return $verified;
    }

    /**
     * CHỨC NĂNG: Bật và duy trì trạng thái `typing_on` liên tục trong suốt thời gian AI suy luận.
     * - Zalo Cá nhân: dùng `typing_keepalive` nội bộ tại Node `zca-bridge` (tự gửi lặp mỗi ~3.5s, tự tắt khi gửi tin).
     * - Messenger & nền tảng khác: gửi `typing_on` ngay + hẹn `TypingHeartbeatJob` mỗi 10s khi queue chạy bất đồng bộ.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, TypingIndicatorDriverContract $driver, int $aiTimeoutSeconds.
     * OUTPUT: array{active: bool, token: ?string}.
     *
     * @return array{active: bool, token: ?string}
     */
    protected function startContinuousTyping(
        InboxChannel $channel,
        InboxConversation $conversation,
        TypingIndicatorDriverContract $driver,
        int $aiTimeoutSeconds,
    ): array {
        if ($channel->platform === InboxPlatform::ZaloPersonal->value) {
            $driver->sendTypingIndicator($channel, $conversation, 'typing_keepalive');

            return ['active' => true, 'token' => null];
        }

        $driver->sendTypingIndicator($channel, $conversation, 'typing_on');

        $token = (string) Str::uuid();
        $ttlSeconds = max(20, $aiTimeoutSeconds + 15);
        Cache::put(TypingHeartbeatJob::cacheKey($conversation->id), $token, now()->addSeconds($ttlSeconds));

        $isAsyncQueue = config('queue.default') !== 'sync'
            || Queue::getFacadeRoot() instanceof QueueFake;

        if ($isAsyncQueue) {
            $intervalSeconds = 10;
            $maxBeats = max(1, (int) ceil($aiTimeoutSeconds / $intervalSeconds));
            TypingHeartbeatJob::dispatch(
                conversationId: $conversation->id,
                token: $token,
                intervalSeconds: $intervalSeconds,
                maxBeats: $maxBeats,
                beatIndex: 1,
            )->delay($intervalSeconds);
        }

        return ['active' => true, 'token' => $token];
    }

    /**
     * CHỨC NĂNG: Dừng bộ giữ nhịp `typing_on` sau khi AI chạy xong (và gửi `typing_off` nếu không gửi tin ra ngoài).
     * INPUT: InboxChannel $channel, InboxConversation $conversation, mixed $driver, array{active: bool, token: ?string} $typingState, bool $sendTypingOff.
     * OUTPUT: void.
     *
     * @param  array{active: bool, token: ?string}  $typingState
     */
    protected function stopContinuousTyping(
        InboxChannel $channel,
        InboxConversation $conversation,
        mixed $driver,
        array $typingState,
        bool $sendTypingOff = false,
    ): void {
        if (empty($typingState['active'])) {
            return;
        }

        $token = $typingState['token'] ?? null;
        if (is_string($token) && $token !== '') {
            $cacheKey = TypingHeartbeatJob::cacheKey($conversation->id);
            if (Cache::get($cacheKey) === $token) {
                Cache::forget($cacheKey);
            }
        }

        if ($sendTypingOff && $driver instanceof TypingIndicatorDriverContract) {
            try {
                $driver->sendTypingIndicator($channel, $conversation, 'typing_off');
            } catch (Throwable) {
                // Best-effort: lỗi dừng typing không được ảnh hưởng luồng chính.
            }
        }
    }

    /**
     * CHỨC NĂNG: Suy ra chính sách & ngưỡng tách bong bóng chat từ công tắc Kênh + DNA field `bubble_split_strategy`.
     * INPUT: InboxChannel $channel, ?WritingProfileSnapshotDto $writingSnapshot.
     * OUTPUT: array{enabled: bool, strategy: string, max_bubbles: int, min_total_chars: int, min_bubble_chars: int}.
     *
     * @return array{enabled: bool, strategy: string, max_bubbles: int, min_total_chars: int, min_bubble_chars: int}
     */
    protected function resolveBubbleSplitPolicy(
        InboxChannel $channel,
        ?WritingProfileSnapshotDto $writingSnapshot,
    ): array {
        if (! $this->config->aiSplitBubblesEnabled($channel)) {
            return [
                'enabled'          => false,
                'strategy'         => 'single_message',
                'max_bubbles'      => 1,
                'min_total_chars'  => PHP_INT_MAX,
                'min_bubble_chars' => 0,
            ];
        }

        $strategy = $this->extractBubbleSplitStrategy($writingSnapshot);
        if ($strategy === 'single_message') {
            return [
                'enabled'          => false,
                'strategy'         => 'single_message',
                'max_bubbles'      => 1,
                'min_total_chars'  => PHP_INT_MAX,
                'min_bubble_chars' => 0,
            ];
        }

        $maxBubbles = $this->config->aiMaxBubbles($channel);

        if ($strategy === 'quick_chat_bubbles') {
            return [
                'enabled'          => true,
                'strategy'         => 'quick_chat_bubbles',
                'max_bubbles'      => $maxBubbles,
                'min_total_chars'  => 65,
                'min_bubble_chars' => 16,
            ];
        }

        return [
            'enabled'          => true,
            'strategy'         => 'natural_by_intent',
            'max_bubbles'      => $maxBubbles,
            'min_total_chars'  => 120,
            'min_bubble_chars' => 28,
        ];
    }

    /**
     * CHỨC NĂNG: Trích giá trị `syntax_cadence.bubble_split_strategy` từ Snapshot DNA Văn phong (bỏ qua `unknown`).
     * INPUT: ?WritingProfileSnapshotDto $writingSnapshot. OUTPUT: string.
     */
    protected function extractBubbleSplitStrategy(?WritingProfileSnapshotDto $writingSnapshot): string
    {
        if ($writingSnapshot === null) {
            return 'natural_by_intent';
        }

        $raw = $writingSnapshot->dnaJson['syntax_cadence']['bubble_split_strategy'] ?? null;
        if (is_array($raw)) {
            $state = strtolower(trim((string) ($raw['state'] ?? '')));
            if ($state === DnaBlueprintService::STATE_UNKNOWN) {
                return 'natural_by_intent';
            }
            $value = trim((string) ($raw['value'] ?? ''));
        } else {
            $value = trim((string) $raw);
        }

        if (in_array($value, ['single_message', 'natural_by_intent', 'quick_chat_bubbles'], true)) {
            return $value;
        }

        return 'natural_by_intent';
    }

    /**
     * CHỨC NĂNG: Tách `reply_text` có dòng trống (`\n\n`) thành tối đa 2–3 bong bóng tin nhắn ngắn tự nhiên,
     * tôn trọng ngưỡng độ dài tổng để không chẻ vụn câu ngắn, giữ liền tiêu đề kết thúc bằng `:` với danh sách liệt kê.
     * INPUT: string $replyText, int $maxBubbles, int $minTotalChars, int $minBubbleChars.
     * OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function splitReplyIntoBubbles(
        string $replyText,
        int $maxBubbles = 3,
        int $minTotalChars = 120,
        int $minBubbleChars = 28,
    ): array {
        $trimmed = trim($replyText);
        if ($trimmed === '' || $maxBubbles <= 1) {
            return $trimmed === '' ? [] : [$trimmed];
        }

        if ($minTotalChars > 0 && mb_strlen($trimmed, 'UTF-8') < $minTotalChars) {
            return [$trimmed];
        }

        $rawBlocks = preg_split('/\R{2,}/u', $trimmed) ?: [];
        $rawBlocks = array_values(array_filter(
            array_map(static fn (string $b): string => trim($b), $rawBlocks),
            static fn (string $b): bool => $b !== '',
        ));

        if (count($rawBlocks) <= 1) {
            return [$trimmed];
        }

        $merged = [];
        foreach ($rawBlocks as $block) {
            $lastIndex = count($merged) - 1;
            $startsWithBullet = preg_match('/^(?:[-*•–—]|\d+[.)])\s+/u', $block) === 1;
            $isTinyFragment = mb_strlen($block, 'UTF-8') < $minBubbleChars && ! str_contains($block, '?');

            if ($lastIndex >= 0 && $startsWithBullet && str_ends_with(rtrim($merged[$lastIndex]), ':')) {
                $merged[$lastIndex] .= "\n" . $block;
                continue;
            }

            if ($lastIndex >= 0 && $isTinyFragment) {
                $merged[$lastIndex] .= "\n" . $block;
                continue;
            }

            $merged[] = $block;
        }

        // Nếu đoạn đầu chỉ là lời chào/mở đầu quá ngắn không phải câu hỏi, gộp xuống đoạn 2 cho tự nhiên.
        if (
            count($merged) >= 2
            && mb_strlen($merged[0], 'UTF-8') < $minBubbleChars
            && ! str_contains($merged[0], '?')
        ) {
            $first = array_shift($merged);
            $merged[0] = $first . "\n" . $merged[0];
        }

        while (count($merged) > $maxBubbles) {
            $tail = array_pop($merged);
            $merged[count($merged) - 1] .= "\n\n" . $tail;
        }

        return array_values($merged);
    }

    /**
     * CHỨC NĂNG: Gắn `@TênKhách` và payload `mentions` cho `zca-bridge` khi AI tự trả lời trong Nhóm Zalo.
     * INPUT: InboxChannel $channel, InboxConversation $conversation, array<string, mixed> $windowBundle, string $replyText.
     * OUTPUT: array{reply_text: string, mentions: list<array<string, mixed>>}.
     *
     * @param  array<string, mixed>  $windowBundle
     * @return array{reply_text: string, mentions: list<array<string, mixed>>}
     */
    protected function resolveGroupReplyMention(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        string $replyText,
    ): array {
        if (
            $channel->platform !== InboxPlatform::ZaloPersonal->value
            || $conversation->thread_type !== 'group'
            || trim($replyText) === ''
        ) {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        $tagMode = $this->config->groupTagCustomerMode($channel);
        if ($tagMode === 'off') {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        $ownUid = trim((string) ($channel->external_channel_id ?? ''));
        $ownerUids = array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            (array) $channel->setting('owner_zalo_uids', [])
        ), static fn (string $v): bool => $v !== ''));

        /** @var Collection<int, InboxMessage> $allMessages */
        $allMessages = $windowBundle['all'] instanceof Collection
            ? $windowBundle['all']
            : collect();

        $targetUid = null;
        $targetName = null;
        $customerTaggedBot = false;

        foreach ($allMessages->reverse() as $msg) {
            if (! $msg instanceof InboxMessage) {
                continue;
            }
            if ($msg->direction === MessageDirection::Outbound->value && $msg->sender_type === MessageSenderType::AiAuto->value) {
                break;
            }
            if ($msg->direction !== MessageDirection::Inbound->value || $msg->sender_type !== MessageSenderType::Customer->value) {
                continue;
            }

            $payload = is_array($msg->platform_payload_json) ? $msg->platform_payload_json : [];
            $uid = trim((string) ($payload['sender_uid'] ?? ''));
            $name = ltrim(trim((string) ($payload['sender_name'] ?? '')), '@ ');

            if ($uid === '' || $name === '' || ($ownUid !== '' && $uid === $ownUid) || in_array($uid, $ownerUids, true)) {
                continue;
            }

            if ($targetUid === null) {
                $targetUid = $uid;
                $targetName = $name;
            }

            if ($uid === $targetUid && $this->config->messageMentionsBot($channel, $msg)) {
                $customerTaggedBot = true;
            }
        }

        if ($targetUid === null || $targetName === null) {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        if ($tagMode === 'when_mentioned' && ! $customerTaggedBot) {
            return ['reply_text' => $replyText, 'mentions' => []];
        }

        $mentionText = "@{$targetName}";
        $trimmedReply = ltrim($replyText);
        if (str_starts_with(mb_strtolower($trimmedReply, 'UTF-8'), mb_strtolower($mentionText, 'UTF-8'))) {
            $mentionLen = mb_strlen($mentionText, 'UTF-8');
            $actualMentionText = mb_substr($trimmedReply, 0, $mentionLen, 'UTF-8');
            $finalText = $trimmedReply;
        } else {
            $actualMentionText = $mentionText;
            $mentionLen = mb_strlen($mentionText, 'UTF-8');
            $finalText = "{$mentionText} {$trimmedReply}";
        }

        return [
            'reply_text' => $finalText,
            'mentions'   => [[
                'uid'          => $targetUid,
                'pos'          => 0,
                'len'          => $mentionLen,
                'mention_text' => $actualMentionText,
            ]],
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra ngưỡng và đẩy job nén tóm tắt cuốn chiếu chạy nền (không làm chậm luồng tư vấn chính).
     * INPUT: InboxConversation $conversation. OUTPUT: void.
     */
    protected function scheduleRollingSummaryIfNeeded(InboxConversation $conversation): void
    {
        try {
            app(ConversationRollingSummaryService::class)->dispatchBackgroundUpdate($conversation);
        } catch (Throwable) {
            // Bỏ qua lỗi phụ trợ để không ảnh hưởng lượt gửi tin hoặc lưu nháp.
        }
    }
}
