<?php

namespace Modules\OmniInbox\Services;

use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Registries\AgentPresetRegistry;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\AgentSkillRegistryContract;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Ai\Memory\ConversationInsightMemory;
use Modules\OmniInbox\Ai\Memory\ConversationRollingSummaryService;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\RunShadowWorkflowJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\Orchestrator\AgentArtifactSyncer;
use Modules\OmniInbox\Services\Orchestrator\AiReplyPostProcessor;
use Modules\OmniInbox\Services\Orchestrator\OutboundAiReplyDispatcher;
use Modules\OmniInbox\Services\Orchestrator\TypingIndicatorCoordinator;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Models\WritingProfile;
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
    protected readonly AiReplyPostProcessor $postProcessor;

    protected readonly TypingIndicatorCoordinator $typingCoordinator;

    protected readonly OutboundAiReplyDispatcher $outboundDispatcher;

    protected readonly AgentArtifactSyncer $artifactSyncer;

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
        ?AiReplyPostProcessor $postProcessor = null,
        ?TypingIndicatorCoordinator $typingCoordinator = null,
        ?OutboundAiReplyDispatcher $outboundDispatcher = null,
        ?AgentArtifactSyncer $artifactSyncer = null,
    ) {
        $this->postProcessor = $postProcessor ?? app(AiReplyPostProcessor::class);
        $this->typingCoordinator = $typingCoordinator ?? app(TypingIndicatorCoordinator::class);
        $this->outboundDispatcher = $outboundDispatcher ?? app(OutboundAiReplyDispatcher::class);
        $this->artifactSyncer = $artifactSyncer ?? new AgentArtifactSyncer(
            $config,
            $presetRegistry,
            $presetSync,
            $skillRegistry,
            $skillSync,
        );
    }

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
        ?string $bossDirective = null,
        ?string $overrideAgentCode = null,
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

        $this->artifactSyncer->ensureSynced();

        $writingProfile = $this->artifactSyncer->resolveWritingProfile($channel, $conversation);
        $writingSnapshot = null;
        if ($writingProfile !== null) {
            try {
                $writingSnapshot = app(WritingProfileSnapshotService::class)->snapshot($writingProfile);
            } catch (Throwable) {
                $writingSnapshot = null;
            }
        }
        $visualStyle = $this->artifactSyncer->resolveVisualStyle($channel, $conversation);
        $cleanDirective = trim((string) ($bossDirective ?? ''));
        $hasBossDirective = $cleanDirective !== '';
        $autoImageAllowed = ! $analysisOnly && $this->config->autoGenerateImageEnabled($channel);
        $allowAiSilence = ($hasBossDirective || $forceDraftOnly) ? false : $this->config->allowAiSilence($channel);
        $presetCode = trim((string) ($overrideAgentCode ?? '')) !== ''
            ? trim((string) $overrideAgentCode)
            : $this->config->agentPresetKey($channel);

        $windowBundle = $this->resolveOfflineWindow($conversation);
        $hasPendingOwnerSummon = ! $analysisOnly
            && $this->config->hasPendingOwnerSummon($channel, $conversation, $windowBundle['all']);
        if ($hasPendingOwnerSummon) {
            $allowAiSilence = false;
        }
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

        $actingUserId = $initiatorUserId ?? $conversation->assigned_user_id ?? $channel->created_by;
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

        // Nhánh W9: Nếu kênh có gắn AI Workflow đang xuất bản & kích hoạt -> ủy quyền qua `WorkflowDispatcherContract`.
        // Kênh không gắn workflow (hoặc chạy analysisOnly / chỉ thị Sếp / phòng nội bộ) giữ nguyên luồng Agent tự do 100%.
        // Phân tách 2 tình huống khi Chủ shop `@tag` gọi bot trong nhóm (`$hasPendingOwnerSummon`):
        // - Tình huống B (lệnh trực tiếp lên đơn / tạo đơn / chốt đơn / xuất báo giá / gửi phiếu):
        //   Chủ động hủy sạch phiên Workflow đang mở (xóa `timeout_at` & `timeout_handle` để không bắn tin nhắc sau 2h)
        //   và đi thẳng xuống Agent kênh full tool (hỗ trợ nhiều dòng sản phẩm, khóa giá `owner_chat`, xuất PNG trong 1 lượt).
        // - Tình huống A (chủ chỉ bổ sung thông số lẻ như "decal nhựa 7x5cm"):
        //   Vẫn đẩy cụm tin của chủ vào Workflow để `CollectBrief` bóc tách thông số thay khách và chạy tiếp quy trình.
        $assignedWorkflowId = (
            ! $analysisOnly
            && ! $hasBossDirective
            && trim((string) ($overrideAgentCode ?? '')) === ''
            && ! $conversation->isTrainingRoom()
            && ! $conversation->isExecutiveRoom()
        ) ? $this->config->workflowId($channel) : null;

        if (
            $assignedWorkflowId !== null
            && $hasPendingOwnerSummon
            && app()->bound(WorkflowDispatcherContract::class)
            && $this->isDirectOwnerOrderCommand($windowBundle)
        ) {
            if ($this->config->workflowMode($channel) !== 'shadow') {
                app(WorkflowDispatcherContract::class)->cancelActiveRuns(
                    InboxWorkflowChannelResponder::CHANNEL_TYPE,
                    (int) $conversation->id,
                    'Chủ shop @tag tiếp quản lên đơn / xuất báo giá trực tiếp.',
                );
            }

            $assignedWorkflowId = null;
        }

        if ($assignedWorkflowId !== null && app()->bound(WorkflowDispatcherContract::class)) {
            $workflowMode = $this->config->workflowMode($channel);

            if ($workflowMode === 'shadow') {
                // Task 6 (Shadow Mode): đẩy job chạy ngầm đối chiếu, KHÔNG cản trở Agent kênh trả lời thật bên dưới.
                $this->dispatchShadowWorkflow(
                    workflowId: $assignedWorkflowId,
                    channel: $channel,
                    conversation: $conversation,
                    windowBundle: $windowBundle,
                    writingProfile: $writingProfile,
                    writingSnapshot: $writingSnapshot,
                    visualStyle: $visualStyle,
                    autoImageAllowed: $autoImageAllowed,
                    actingUserId: $actingUserId ? (int) $actingUserId : null,
                    replyWindowOpen: $replyWindowOpen,
                    replyWindowReason: $replyWindowReason,
                    hasPendingOwnerSummon: $hasPendingOwnerSummon,
                );
            } else {
                $workflowResult = $this->dispatchToWorkflow(
                    workflowId: $assignedWorkflowId,
                    channel: $channel,
                    conversation: $conversation,
                    driver: $driver,
                    windowBundle: $windowBundle,
                    writingProfile: $writingProfile,
                    writingSnapshot: $writingSnapshot,
                    visualStyle: $visualStyle,
                    autoImageAllowed: $autoImageAllowed,
                    actingUserId: $actingUserId ? (int) $actingUserId : null,
                    forceDraftOnly: $forceDraftOnly,
                    replyWindowOpen: $replyWindowOpen,
                    replyWindowReason: $replyWindowReason,
                    expectedDebounceToken: $expectedDebounceToken,
                    hasPendingOwnerSummon: $hasPendingOwnerSummon,
                );

                // Nếu Entry Guard từ chối mở phiên (vd: khách chỉ nhắn "Alo em"), rơi êm xuống Agent kênh tự do bên dưới.
                if (($workflowResult['status'] ?? null) !== 'declined_entry_guard') {
                    return $workflowResult;
                }
            }
        }

        $prompt = $this->memoryAssembler->buildPrompt(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
            windowBundle: $windowBundle,
            analysisOnly: $analysisOnly,
            writingSnapshot: $writingSnapshot,
            forceDraftOnly: $forceDraftOnly,
            bossDirective: $hasBossDirective ? $cleanDirective : null,
        );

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
                'boss_directive'           => $hasBossDirective ? $cleanDirective : null,
            ], static fn ($v): bool => $v !== null),
        );

        $aiTimeoutSeconds = $this->config->aiTimeoutSeconds();
        $shouldShowTyping = ! $analysisOnly
            && ! $forceDraftOnly
            && $conversation->ai_mode === ConversationAiMode::AiAuto->value
            && $replyWindowOpen
            && $driver instanceof TypingIndicatorDriverContract;

        // Bật và duy trì bong bóng 3 chấm (`typing_on`) liên tục cho tới khi AI trả lời xong.
        $typingState = $shouldShowTyping
            ? $this->typingCoordinator->start($channel, $conversation, $driver, $aiTimeoutSeconds)
            : ['active' => false, 'token' => null];

        $operation = match (true) {
            $analysisOnly     => 'inbox_ai_insights',
            $hasBossDirective => 'inbox_boss_delegation',
            $forceDraftOnly   => 'inbox_manual_draft',
            default           => 'inbox_auto_consult',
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
                overrideOutputSchema: SalesConsultantPreset::structuredOutputSchema(),
            ));
        } catch (Throwable $e) {
            $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: true);
            throw $e;
        }

        // Mốc kiểm tra A2.2 (sau LLM, trước khi lưu/gửi tin): chặn tuyệt đối việc gửi câu trả lời lỗi thời hoặc cướp lời chủ shop.
        if ($this->config->doubleCheckAfterLlm()) {
            $latest = $conversation->fresh();
            if ($latest === null) {
                $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: true);

                return ['status' => 'skipped', 'reason' => 'conversation_not_found'];
            }
            if ($expectedDebounceToken !== null && $latest->debounce_token !== $expectedDebounceToken) {
                $this->typingCoordinator->stop(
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
                    $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: true);

                    return ['status' => 'skipped', 'reason' => 'human_intervened_after_llm'];
                }
            }
        }

        $parsed = $this->postProcessor->parseAgentOutput($result, $analysisOnly, $allowAiSilence);
        $replyText = $parsed['reply_text'];
        $insightsUpdates = $this->insightMemory->buildPersistenceAttributes(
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

        $attachments = $this->postProcessor->extractGeneratedAttachments($result->toolTraces);
        $replyQuotesByBubble = $this->postProcessor->extractReplyQuotes($result->toolTraces, $conversation->id);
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
            && (! $allowAiSilence || ($parsed['should_reply'] ?? true) !== false)
            && ($replyText !== '' || $attachments !== []);

        if ($shouldAutoSend) {
            // Dừng heartbeat trên Laravel (không gửi typing_off để tránh thừa request trước khi tin 1 gửi đi).
            $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: false);

            $autoResult = $this->outboundDispatcher->dispatchAutoReply(
                channel: $channel,
                conversation: $conversation,
                result: $result,
                replyText: $replyText,
                writingSnapshot: $writingSnapshot,
                windowBundle: $windowBundle,
                attachments: $attachments,
                replyQuotesByBubble: $replyQuotesByBubble,
                insightsUpdates: $insightsUpdates,
            );
            $this->scheduleRollingSummaryIfNeeded($conversation);

            return $autoResult;
        }

        // Không tự gửi tin (rơi về nháp hoặc rỗng) -> dừng giữ nhịp typing_on ngay lập tức.
        $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: true);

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

        // Nếu AI chủ động quyết định im lặng kết thúc lượt (vd: khách chỉ nhắn "Dạ", "Ok", thả sticker)
        // thì dừng sạch sẽ: không gửi tin và không lưu bản nháp rỗng, nhưng vẫn lưu cập nhật phân tích/checklist.
        $shouldSilence = ! $forceDraftOnly
            && ! $analysisOnly
            && (
                ($allowAiSilence && ($parsed['should_reply'] ?? true) === false)
                || ($replyText === '' && $attachments === [])
            );

        if ($shouldSilence) {
            if ($insightsUpdates !== []) {
                $conversation->forceFill($insightsUpdates)->save();
                ConversationUpdated::dispatch($conversation, null, 'ai_insights_updated');
            }
            $this->scheduleRollingSummaryIfNeeded($conversation);

            return [
                'status'         => 'skipped',
                'reason'         => 'ai_decided_no_reply',
                'silence_reason' => (string) ($parsed['silence_reason'] ?? ''),
                'execution_id'   => $result->executionId,
                'ai_run_id'      => $result->aiRunId,
                'insights'       => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
            ];
        }

        if (trim($replyText) === '' && $attachments === []) {
            if ($insightsUpdates !== []) {
                $conversation->forceFill($insightsUpdates)->save();
                ConversationUpdated::dispatch($conversation, null, 'ai_insights_updated');
            }
            $this->scheduleRollingSummaryIfNeeded($conversation);

            return [
                'status'         => 'skipped',
                'reason'         => 'empty_draft_returned',
                'silence_reason' => (string) ($parsed['silence_reason'] ?? ''),
                'execution_id'   => $result->executionId,
                'ai_run_id'      => $result->aiRunId,
                'insights'       => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
            ];
        }

        $draftResult = $this->outboundDispatcher->saveDraft(
            conversation: $conversation,
            result: $result,
            replyText: $replyText,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            attachments: $attachments,
            replyQuotesByBubble: $replyQuotesByBubble,
            replyWindowOpen: $replyWindowOpen,
            replyWindowReason: $replyWindowReason,
            insightsUpdates: $insightsUpdates,
        );
        $this->scheduleRollingSummaryIfNeeded($conversation);

        return $draftResult;
    }

    /**
     * CHỨC NĂNG: Ủy quyền cho `ConversationWindowMemory::resolve()` tách lịch sử trước/sau dấu kẹp.
     *
     * @return array{seen: \Illuminate\Support\Collection<int, \Modules\OmniInbox\Models\InboxMessage>, unseen: \Illuminate\Support\Collection<int, \Modules\OmniInbox\Models\InboxMessage>, all: \Illuminate\Support\Collection<int, \Modules\OmniInbox\Models\InboxMessage>, meta: array<string, mixed>}
     */
    protected function resolveOfflineWindow(InboxConversation $conversation): array
    {
        return $this->windowMemory->resolve($conversation);
    }

    /**
     * CHỨC NĂNG: Ủy quyền cho `AgentMemoryAssembler::buildPrompt()` tổng hợp prompt cho Agent.
     *
     * @param  array<string, mixed>  $windowBundle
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
        bool $forceDraftOnly = false,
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
            forceDraftOnly: $forceDraftOnly,
        );
    }
    /**
     * CHỨC NĂNG: Đẩy phiên chạy ngầm đối chiếu Shadow Mode (`isShadow = true`) sang queue nền
     * mà không làm trễ câu trả lời thực tế của Agent kênh tự do.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    protected function dispatchShadowWorkflow(
        int $workflowId,
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        ?WritingProfile $writingProfile,
        ?WritingProfileSnapshotDto $writingSnapshot,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        ?int $actingUserId,
        bool $replyWindowOpen,
        ?string $replyWindowReason,
        bool $hasPendingOwnerSummon = false,
    ): void {
        try {
            $latestMessageText = $this->extractLatestCustomerMessageText($windowBundle, $hasPendingOwnerSummon);
            $hasCustomerAttachments = $this->hasCustomerInboundAttachments($windowBundle, $hasPendingOwnerSummon);
            $channelAgentCode = $this->config->agentPresetKey($channel);
            $personaName = $this->config->aiPersonaName($channel);

            $dto = new WorkflowDispatchInputDto(
                triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
                correlationType: InboxWorkflowChannelResponder::CHANNEL_TYPE,
                correlationId: (int) $conversation->id,
                workflowId: $workflowId,
                userId: $actingUserId,
                messageText: $latestMessageText !== '' ? $latestMessageText : null,
                payload: array_filter([
                    'force_draft_only'             => true,
                    'is_owner_summon'              => $hasPendingOwnerSummon ? true : null,
                    'speaker_role'                 => $hasPendingOwnerSummon ? 'owner_staff' : 'customer',
                    'has_customer_attachments'     => $hasCustomerAttachments,
                    'inbox_channel_id'             => (int) $channel->id,
                    'channel_name'                 => (string) $channel->name,
                    'channel_group_id'             => $channel->channel_group_id ? (int) $channel->channel_group_id : null,
                    'platform'                     => (string) $channel->platform,
                    'channel_agent_code'           => $channelAgentCode,
                    'ai_persona_name'              => $personaName,
                    'writing_profile_id'           => $writingProfile?->id,
                    'visual_style_id'              => $visualStyle?->id,
                    'reply_window_open'            => $replyWindowOpen,
                    'reply_window_reason'          => $replyWindowReason,
                    'conversation_history_compact' => $this->memoryAssembler->buildWorkflowCompactContext($channel, $conversation, $windowBundle),
                    'contact'                      => [
                        'id'    => $conversation->contact?->id ? (int) $conversation->contact->id : null,
                        'name'  => $conversation->contact?->display_name,
                        'phone' => $conversation->contact?->phone,
                        'email' => $conversation->contact?->email,
                    ],
                ], static fn (mixed $v): bool => $v !== null),
                isSandbox: false,
                isShadow: true,
            );

            RunShadowWorkflowJob::dispatch($dto->toArray());
        } catch (Throwable) {
            // Không bao giờ để lỗi Shadow Mode ảnh hưởng luồng chat chính.
        }
    }

    /**
     * CHỨC NĂNG: Ủy quyền lượt hội thoại sang `Modules/AiWorkflow` qua `WorkflowDispatcherContract`.
     *
     * @param  array<string, mixed>  $windowBundle
     * @return array<string, mixed>
     */
    protected function dispatchToWorkflow(
        int $workflowId,
        InboxChannel $channel,
        InboxConversation $conversation,
        mixed $driver,
        array $windowBundle,
        ?WritingProfile $writingProfile,
        ?WritingProfileSnapshotDto $writingSnapshot,
        ?VisualStyle $visualStyle,
        bool $autoImageAllowed,
        ?int $actingUserId,
        bool $forceDraftOnly,
        bool $replyWindowOpen,
        ?string $replyWindowReason,
        ?string $expectedDebounceToken = null,
        bool $hasPendingOwnerSummon = false,
    ): array {
        $latestMessageText = $this->extractLatestCustomerMessageText($windowBundle, $hasPendingOwnerSummon);
        $hasCustomerAttachments = $this->hasCustomerInboundAttachments($windowBundle, $hasPendingOwnerSummon);
        $forceDraft = $forceDraftOnly
            || $conversation->ai_mode !== ConversationAiMode::AiAuto->value
            || ! $replyWindowOpen;

        $channelAgentCode = $this->config->agentPresetKey($channel);
        $personaName = $this->config->aiPersonaName($channel);

        $conversationContext = $this->memoryAssembler->buildWorkflowContextSection(
            channel: $channel,
            conversation: $conversation,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            autoImageAllowed: $autoImageAllowed,
            windowBundle: $windowBundle,
            writingSnapshot: $writingSnapshot,
            forceDraftOnly: $forceDraft,
        );
        $compactContext = $this->memoryAssembler->buildWorkflowCompactContext(
            channel: $channel,
            conversation: $conversation,
            windowBundle: $windowBundle,
        );

        $aiTimeoutSeconds = $this->config->aiTimeoutSeconds();
        $shouldShowTyping = ! $forceDraft
            && $driver instanceof TypingIndicatorDriverContract;

        $typingState = $shouldShowTyping
            ? $this->typingCoordinator->start($channel, $conversation, $driver, $aiTimeoutSeconds)
            : ['active' => false, 'token' => null];

        $dto = new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: InboxWorkflowChannelResponder::CHANNEL_TYPE,
            correlationId: (int) $conversation->id,
            workflowId: $workflowId,
            userId: $actingUserId,
            messageText: $latestMessageText !== '' ? $latestMessageText : null,
            payload: array_filter([
                'force_draft_only'             => $forceDraft,
                'initiated_manual_draft'       => $forceDraftOnly,
                'expected_debounce_token'      => $expectedDebounceToken,
                'double_check_after_llm'       => $this->config->doubleCheckAfterLlm(),
                'is_owner_summon'              => $hasPendingOwnerSummon ? true : null,
                'speaker_role'                 => $hasPendingOwnerSummon ? 'owner_staff' : 'customer',
                'has_customer_attachments'     => $hasCustomerAttachments,
                'inbox_channel_id'             => (int) $channel->id,
                'channel_name'                 => (string) $channel->name,
                'channel_group_id'             => $channel->channel_group_id ? (int) $channel->channel_group_id : null,
                'platform'                     => (string) $channel->platform,
                'channel_agent_code'           => $channelAgentCode,
                'ai_persona_name'              => $personaName,
                'writing_profile_id'           => $writingProfile?->id,
                'visual_style_id'              => $visualStyle?->id,
                'reply_window_open'            => $replyWindowOpen,
                'reply_window_reason'          => $replyWindowReason,
                'conversation_context'         => $conversationContext,
                'conversation_history_compact' => $compactContext,
                'contact'                      => [
                    'id'    => $conversation->contact?->id ? (int) $conversation->contact->id : null,
                    'name'  => $conversation->contact?->display_name,
                    'phone' => $conversation->contact?->phone,
                    'email' => $conversation->contact?->email,
                ],
                'context_variables'            => array_filter([
                    'inbox_conversation_id'  => (int) $conversation->id,
                    'inbox_channel_id'       => (int) $channel->id,
                    'channel_agent_code'     => $channelAgentCode,
                    'ai_persona_name'        => $personaName,
                    'writing_profile_id'     => $writingProfile?->id,
                    'visual_style_id'        => $visualStyle?->id,
                    'ai_auto_generate_image' => $autoImageAllowed,
                ], static fn (mixed $v): bool => $v !== null),
            ], static fn (mixed $v): bool => $v !== null),
            isSandbox: false,
        );

        try {
            $summary = app(WorkflowDispatcherContract::class)->dispatch($dto);
        } catch (Throwable $e) {
            $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: true);
            throw $e;
        }

        if (($summary['status'] ?? null) === 'declined_entry_guard') {
            $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: false);

            return [
                'status'      => 'declined_entry_guard',
                'workflow_id' => $workflowId,
                'entry_guard' => $summary['entry_guard'] ?? null,
            ];
        }

        $replies = is_array($summary['replies'] ?? null) ? $summary['replies'] : [];
        $hasSent = false;
        $hasDraft = false;
        $skippedReason = null;
        foreach ($replies as $rep) {
            if (($rep['mode'] ?? '') === 'sent') {
                $hasSent = true;
            } elseif (($rep['mode'] ?? '') === 'draft') {
                $hasDraft = true;
            } elseif (($rep['mode'] ?? '') === 'skipped' && $skippedReason === null) {
                $skippedReason = (string) ($rep['reason'] ?? 'reply_skipped');
            }
        }

        $sendTypingOff = ! $hasSent;
        if (! $hasSent && ! $hasDraft && $skippedReason === 'debounce_superseded_after_llm') {
            $sendTypingOff = $this->config->singleWorkerPerConversation();
        }

        $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: $sendTypingOff);
        ConversationUpdated::dispatch($conversation->fresh() ?? $conversation, null, 'workflow_updated');
        $this->scheduleRollingSummaryIfNeeded($conversation);

        $status = match (true) {
            $hasSent                 => 'auto_sent',
            $hasDraft                => 'draft_saved',
            $skippedReason !== null  => 'skipped',
            default                  => 'workflow_dispatched',
        };

        $response = [
            'status'          => $status,
            'workflow_id'     => $workflowId,
            'workflow_run_id' => $summary['run_id'] ?? null,
            'workflow_status' => $summary['status'] ?? null,
            'current_node_id' => $summary['current_node_id'] ?? null,
            'missing_slots'   => $summary['missing_slots'] ?? [],
            'replies'         => $replies,
            'steps_executed'  => (int) ($summary['steps_executed'] ?? 0),
        ];

        if ($status === 'skipped' && $skippedReason !== null) {
            $response['reason'] = $skippedReason;
        }

        return $response;
    }

    /**
     * CHỨC NĂNG: Nhận diện tin nhắn `@tag` gần nhất của Chủ shop / Nhân viên có phải là lệnh
     * tiếp quản lên đơn / tạo đơn nháp / xuất báo giá trực tiếp hay không (Tình huống B).
     * Nếu khớp -> tự đóng phiên Workflow đang chờ và bàn giao thẳng cho Agent kênh full tool xử lý.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    protected function isDirectOwnerOrderCommand(array $windowBundle): bool
    {
        $messages = $this->collectWorkflowTurnMessages($windowBundle, isOwnerSummon: true);
        $staffTexts = [];

        foreach ($messages as $msg) {
            $payload = is_array($msg->platform_payload_json ?? null) ? $msg->platform_payload_json : [];
            $isStaff = (
                (string) ($msg->direction ?? '') === 'outbound'
                && (string) ($msg->sender_type ?? '') === MessageSenderType::Staff->value
            ) || (($payload['sender_role'] ?? null) === 'owner');
            if (! $isStaff) {
                continue;
            }

            $text = trim((string) ($msg->content ?? ''));
            if ($text !== '') {
                $staffTexts[] = $text;
            }
        }

        if ($staffTexts === []) {
            return false;
        }

        $haystack = mb_strtolower(
            (string) preg_replace('/\s+/u', ' ', implode(' ', $staffTexts)),
            'UTF-8',
        );

        foreach ([
            'lên đơn',
            'len don',
            'tạo đơn',
            'tao don',
            'chốt đơn',
            'chot don',
            'đơn nháp',
            'don nhap',
            'cập nhật đơn',
            'cap nhat don',
            'sửa đơn',
            'sua don',
            'xuất báo giá',
            'xuat bao gia',
            'phiếu báo giá',
            'phieu bao gia',
            'gửi báo giá',
            'gui bao gia',
            'gửi phiếu',
            'gui phieu',
            'in đơn',
            'in don',
        ] as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Trích nội dung cụm tin nhắn mới nhất để truyền vào Workflow:
     * - Lượt khách bình thường (`$isOwnerSummon = false`): gom tin `inbound` chưa xem (fallback tin inbound mới nhất).
     * - Lượt Chủ shop / Nhân viên `@tag` bổ sung thông số hoặc giao lên đơn (`$isOwnerSummon = true`):
     *   gom toàn bộ tin mới phát sinh kể từ sau tin `ai_auto` gần nhất (gồm cả tin `staff` + ảnh thiết kế),
     *   gắn nhãn rõ `[Chủ shop / Nhân viên bổ sung thông số & chỉ thị]` để `CollectBrief` bóc tách chính xác
     *   thay vì lặp lại tin cũ của khách.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    protected function extractLatestCustomerMessageText(array $windowBundle, bool $isOwnerSummon = false): string
    {
        $messages = $this->collectWorkflowTurnMessages($windowBundle, $isOwnerSummon);

        $parts = [];
        foreach ($messages as $msg) {
            $isStaff = (string) ($msg->direction ?? '') === 'outbound'
                && (string) ($msg->sender_type ?? '') === MessageSenderType::Staff->value;
            $text = trim((string) ($msg->content ?? ''));
            if ($text !== '') {
                $parts[] = $isOwnerSummon
                    ? ($isStaff ? "[Chủ shop / Nhân viên bổ sung thông số & chỉ thị]: {$text}" : "[Khách hàng]: {$text}")
                    : $text;
            }

            foreach ((array) ($msg->attachments_json ?? []) as $att) {
                $vision = trim((string) ($att['ai_vision_summary'] ?? ''));
                if ($vision !== '') {
                    $label = $isStaff ? 'Ảnh thiết kế/mẫu Chủ shop gửi' : 'Ảnh khách gửi';
                    $parts[] = "[{$label}: {$vision}]";
                }
            }
        }

        return trim(implode("\n", $parts));
    }

    /**
     * CHỨC NĂNG: Kiểm tra cụm tin nhắn lượt hiện tại có kèm ảnh/tệp mẫu hay không (phục vụ `Entry Guard`).
     *
     * @param  array<string, mixed>  $windowBundle
     */
    protected function hasCustomerInboundAttachments(array $windowBundle, bool $isOwnerSummon = false): bool
    {
        $messages = $this->collectWorkflowTurnMessages($windowBundle, $isOwnerSummon);

        foreach ($messages as $msg) {
            if (is_array($msg->attachments_json ?? null) && $msg->attachments_json !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Gom danh sách tin nhắn đại diện cho lượt kích hoạt Workflow hiện tại.
     *
     * @param  array<string, mixed>  $windowBundle
     * @return \Illuminate\Support\Collection<int, mixed>
     */
    protected function collectWorkflowTurnMessages(array $windowBundle, bool $isOwnerSummon = false): \Illuminate\Support\Collection
    {
        if ($isOwnerSummon) {
            $all = $windowBundle['all'] ?? collect();
            $turn = collect();

            foreach ($all->reverse() as $msg) {
                $senderType = (string) ($msg->sender_type ?? '');
                if (in_array($senderType, [MessageSenderType::AiAuto->value, MessageSenderType::System->value], true)) {
                    break;
                }
                $turn->push($msg);
            }

            if ($turn->isNotEmpty()) {
                return $turn->reverse()->values();
            }

            $lastStaff = $all->reverse()->first(
                static fn ($m): bool => (string) ($m->direction ?? '') === 'outbound'
                    && (string) ($m->sender_type ?? '') === MessageSenderType::Staff->value,
            );
            if ($lastStaff !== null) {
                return collect([$lastStaff]);
            }
        }

        $unseen = $windowBundle['unseen'] ?? collect();
        $inbound = $unseen->filter(static fn ($m): bool => (string) ($m->direction ?? '') === 'inbound')->values();

        if ($inbound->isEmpty()) {
            $all = $windowBundle['all'] ?? collect();
            $lastInbound = $all->reverse()->first(static fn ($m): bool => (string) ($m->direction ?? '') === 'inbound');
            if ($lastInbound !== null) {
                $inbound = collect([$lastInbound]);
            }
        }

        return $inbound;
    }

    /**
     * CHỨC NĂNG: Kiểm tra ngưỡng và đẩy job nén tóm tắt cuốn chiếu chạy nền (không làm chậm luồng tư vấn chính).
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
