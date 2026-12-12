<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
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
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\OmniInbox\Ai\Skills\SalesConsultationSkill;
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
use Modules\VisualStyle\Services\VisualStyleSnapshotService;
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
     * CHỨC NĂNG: Khởi tạo orchestrator với các service cấu hình, driver và AiAgentStudio.
     * INPUT: OmniInboxConfigService, InboxDriverManager, AgentStudioRunner, AgentPresetRegistry,
     *        AgentPresetSyncService, AgentSkillRegistryContract, AgentSkillSyncService.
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
        protected readonly ConversationSeenWatermarkService $seenWatermark,
        protected readonly ConversationWorkChecklistService $workChecklist,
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

            return [
                'status'       => 'insights_updated',
                'insights'     => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
                'execution_id' => $result->executionId,
                'ai_run_id'    => $result->aiRunId,
            ];
        }

        $attachments = $this->extractGeneratedAttachments($result->toolTraces);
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
                $bubbleMessageType = ($bubbleAttachments !== [] && $bubbleText === '')
                    ? MessageType::Image->value
                    : MessageType::Text->value;
                $bubbleSentAt = $now->copy()->addSeconds($idx * 2);

                /** @var InboxMessage $outbound */
                $outbound = InboxMessage::query()->create([
                    'conversation_id'       => $conversation->id,
                    'direction'             => MessageDirection::Outbound->value,
                    'sender_type'           => MessageSenderType::AiAuto->value,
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
            'outside_reply_window' => ! $replyWindowOpen,
            'reply_window_reason'  => $replyWindowReason,
        ];

        $conversation->forceFill(array_merge([
            'pending_ai_draft_text'      => $replyText,
            'pending_ai_draft_meta_json' => $draftMeta,
        ], $insightsUpdates))->save();

        ConversationUpdated::dispatch($conversation, null, 'ai_draft_saved');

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

            if (class_exists(UpdateContactInfoTool::class)) {
                $tools = is_array($agent->enabled_tools_json) ? $agent->enabled_tools_json : [];
                if (! in_array(UpdateContactInfoTool::KEY, $tools, true)) {
                    $tools[] = UpdateContactInfoTool::KEY;
                    $agent->enabled_tools_json = array_values(array_unique($tools));
                    $dirty = true;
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
     * CHỨC NĂNG: Tách lịch sử tin nhắn gần đây thành 2 vùng `[ĐÃ XEM TRƯỚC ĐÓ]` và
     * `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]` dựa theo dấu kẹp `staff_last_seen_message_id`.
     * INPUT: InboxConversation $conversation.
     * OUTPUT: array{seen: Collection, unseen: Collection, all: Collection, meta: array<string, mixed>}.
     *
     * @return array{seen: Collection<int, InboxMessage>, unseen: Collection<int, InboxMessage>, all: Collection<int, InboxMessage>, meta: array<string, mixed>}
     */
    protected function resolveOfflineWindow(InboxConversation $conversation): array
    {
        $historyLimit = $this->config->maxHistoryMessages();
        $messages = $conversation->messages()
            ->reorder()
            ->orderByDesc('id')
            ->limit($historyLimit)
            ->get()
            ->reverse()
            ->values();

        $checkpointId = $this->seenWatermark->resolveEffectiveCheckpointId($conversation);

        if ($checkpointId !== null) {
            $seen = $messages->filter(static fn (InboxMessage $m): bool => (int) $m->id <= $checkpointId)->values();
            $unseen = $messages->filter(static fn (InboxMessage $m): bool => (int) $m->id > $checkpointId)->values();
        } else {
            $seen = collect();
            $unseen = $messages->values();
        }

        $firstUnseen = $unseen->first();
        $lastUnseen = $unseen->last();

        return [
            'seen'   => $seen,
            'unseen' => $unseen,
            'all'    => $messages,
            'meta'   => [
                'checkpoint_message_id'  => $checkpointId,
                'window_from_message_id' => $firstUnseen?->id !== null ? (int) $firstUnseen->id : null,
                'window_to_message_id'   => $lastUnseen?->id !== null ? (int) $lastUnseen->id : null,
                'window_from_at'         => $firstUnseen?->sent_at?->toIso8601String(),
                'window_to_at'           => $lastUnseen?->sent_at?->toIso8601String(),
                'delta_messages_count'   => $unseen->count(),
                'customer_delta_count'   => $unseen->where('direction', MessageDirection::Inbound->value)->count(),
                'ai_delta_count'         => $unseen->where('sender_type', MessageSenderType::AiAuto->value)->count(),
            ],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp prompt 6 phần đưa vào `AgentStudioRunner` (kèm phân vùng
     * trước/sau dấu kẹp đã xem và trạng thái Bộ sườn Công việc 3 chặng).
     * =====================================================================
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
        $seenMessages = $windowBundle['seen'];
        $unseenMessages = $windowBundle['unseen'];
        $windowMeta = $windowBundle['meta'];
        $sections = [];

        $isGroup = $conversation->thread_type === 'group';
        $contact = $conversation->contact;
        $infoLines = [
            '## 1. THÔNG TIN HỘI THOẠI & KHÁCH HÀNG',
            "- ID hội thoại OmniInbox: {$conversation->id}",
            "- Kênh: {$channel->name} ({$channel->platform})",
            '- Loại hội thoại: ' . ($isGroup ? 'Nhóm chat 3 bên (Chủ shop + Trợ lý AI + Khách hàng)' : 'Chat trực tiếp 1-1'),
            '- Khách hàng: ' . ($contact?->display_name ?? 'Khách'),
            '- SĐT: ' . ($contact?->phone ?: 'Chưa có') . ' | Email: ' . ($contact?->email ?: 'Chưa có'),
            '- Địa chỉ: ' . ($contact?->address ?: 'Chưa có'),
            '- Ghi chú CRM: ' . ($contact?->notes ?: 'Không có'),
            '- Ngữ cảnh trang/kênh (context_json): ' . json_encode($conversation->context_json ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($isGroup) {
            $infoLines[] = '- Quy tắc Nhóm 3 bên: Tuyệt đối tuân thủ mức giá, chiết khấu, thời hạn và cam kết mà [Chủ shop - ...] đã chốt trước đó trong nhóm; xưng hô đúng vai Trợ lý của shop và không hỏi lại thông tin Chủ shop đã giải quyết.';
        }
        $sections[] = implode("\n", $infoLines);

        $instructionLines = [];
        if ($globalNotes = $this->config->globalSalesInstructions()) {
            $instructionLines[] = $globalNotes;
        }

        $specialCases = $this->config->specialCaseScenarios();
        if ($specialCases !== []) {
            $instructionLines[] = '### Tình huống đặc biệt (áp dụng khi đúng ngữ cảnh hội thoại)';
            foreach ($specialCases as $case) {
                $cond = $case['condition'] !== '' ? " (Khi: {$case['condition']})" : '';
                $instructionLines[] = "- **{$case['title']}**{$cond}: Dựa theo hướng dẫn sau để diễn đạt linh hoạt cho khớp văn phong: \"{$case['guidance']}\"";
            }
        }

        if ($instructionLines !== []) {
            $sections[] = "## 2. CHỈ DẪN BÁN HÀNG CHUNG & KỊCH BẢN ĐẶC BIỆT\n" . implode("\n", $instructionLines);
        }

        if ($writingProfile !== null) {
            try {
                $snapshot = $writingSnapshot ?? app(WritingProfileSnapshotService::class)->snapshot($writingProfile);
                $voiceLines = [
                    "## 3. HỒ SƠ GIỌNG VĂN ÁP DỤNG (WritingStyle #{$writingProfile->id}: {$writingProfile->name})",
                    $snapshot->compiledSystemPrompt,
                ];
                if ($snapshot->styleAnchors !== []) {
                    $anchorExcerpts = array_map(
                        static fn (array $a): string => '- [' . ($a['role'] ?: 'mẫu') . '] ' . ($a['excerpt'] ?? ''),
                        array_slice($snapshot->styleAnchors, 0, 3)
                    );
                    $voiceLines[] = "Đoạn neo nhịp điệu (chỉ học nhịp, KHÔNG chép nguyên văn):\n" . implode("\n", $anchorExcerpts);
                }
                if ($snapshot->sourceSpecificItems !== []) {
                    $voiceLines[] = 'Dữ kiện riêng bài mẫu (KHÔNG được lặp lại): ' . implode(', ', $snapshot->sourceSpecificItems);
                }
                $sections[] = implode("\n\n", $voiceLines);
            } catch (Throwable) {
                $sections[] = "## 3. WRITING PROFILE\n- writing_profile_id: {$writingProfile->id} ({$writingProfile->name})";
            }
        }

        if ($visualStyle !== null) {
            try {
                $vSnap = app(VisualStyleSnapshotService::class)->snapshot($visualStyle);
                $sections[] = implode("\n", [
                    "## 4. PHONG CÁCH HÌNH ẢNH MẶC ĐỊNH (VisualStyle #{$visualStyle->id}: {$visualStyle->name})",
                    '- Trạng thái cho phép AI tự sinh ảnh mockup (`ai_auto_generate_image`): ' . ($autoImageAllowed ? 'CÓ' : 'KHÔNG'),
                    '- Reference Media ID: ' . ($vSnap->referenceMediaId ?? 'Không có'),
                    '- Tóm tắt DNA hình ảnh: ' . json_encode($vSnap->dnaJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            } catch (Throwable) {
                $sections[] = "## 4. VISUAL STYLE\n- visual_style_id: {$visualStyle->id} ({$visualStyle->name}) | ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ' : 'KHÔNG');
            }
        } else {
            $sections[] = "## 4. HÌNH ẢNH MOCKUP\n- ai_auto_generate_image: " . ($autoImageAllowed ? 'CÓ (chưa chỉ định Visual Style mặc định)' : 'KHÔNG');
        }

        $sections[] = "## 5. BỘ SƯỜN CÔNG VIỆC 3 CHẶNG CỦA HỘI THOẠI\n" . $this->workChecklist->formatForPrompt($conversation);

        $transcriptLines = ['## 6. LỊCH SỬ TIN NHẮN GẦN ĐÂY (PHÂN VÙNG THEO MỐC ĐÃ XEM CỦA NHÂN VIÊN)'];
        if ($seenMessages->isEmpty() && $unseenMessages->isEmpty()) {
            $transcriptLines[] = '(Chưa có tin nhắn nào)';
        } else {
            if ($seenMessages->isNotEmpty()) {
                $transcriptLines[] = '### [ĐÃ XEM TRƯỚC ĐÓ] (Ngữ cảnh nền trước dấu kẹp nhân viên)';
                foreach ($seenMessages as $m) {
                    $transcriptLines[] = $this->formatTranscriptLine($m, $isGroup);
                }
            }

            if ($unseenMessages->isNotEmpty()) {
                $fromLabel = $unseenMessages->first()?->sent_at?->format('H:i') ?? '';
                $toLabel = $unseenMessages->last()?->sent_at?->format('H:i') ?? '';
                $timeSpan = $fromLabel !== '' ? " ({$fromLabel} – {$toLabel})" : '';
                $transcriptLines[] = "### [PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]{$timeSpan} — {$windowMeta['delta_messages_count']} tin mới ({$windowMeta['customer_delta_count']} khách, {$windowMeta['ai_delta_count']} AI Auto)";
                foreach ($unseenMessages as $m) {
                    $transcriptLines[] = $this->formatTranscriptLine($m, $isGroup);
                }
            } else {
                $seenAtLabel = $conversation->staff_last_seen_at ? $conversation->staff_last_seen_at->format('d/m H:i') : 'lần xem gần nhất';
                $transcriptLines[] = "### [PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]\n(Không có tin nhắn mới kể từ {$seenAtLabel})";
            }
        }
        $sections[] = implode("\n", $transcriptLines);

        $groupContactGuard = $isGroup
            ? ' Trong nhóm chat nhiều người, CHỈ cập nhật SĐT/liên hệ từ tin nhắn hoặc danh thiếp (`Danh thiếp liên hệ Zalo` có kèm `(SĐT: ...)`) do chính Khách hàng gửi; tuyệt đối KHÔNG lấy SĐT từ danh thiếp hay chữ ký của Chủ shop (`Chủ shop (Zalo)`) hoặc Nhân viên.'
            : '';

        $updateContactHint = class_exists(UpdateContactInfoTool::class)
            ? ' Nếu khách có nhắn hoặc cập nhật SĐT, gửi danh thiếp có kèm SĐT, địa chỉ, email hay tên thật, hãy gọi ngay `omni_inbox.update_contact_info` để lưu vào mục Thông tin khách hàng.' . $groupContactGuard
            : '';

        if ($analysisOnly) {
            $sections[] = "## YÊU CẦU (CHẾ ĐỘ CHỈ PHÂN TÍCH — analysis_only)\n"
                . "Chỉ phân tích hội thoại cho AI Assistant, KHÔNG soạn tin gửi khách (`reply_text` đặt là chuỗi rỗng `\"\"`) và KHÔNG gọi `media.generate_image` hay `omni_inbox.escalate_to_staff`.{$updateContactHint}\n"
                . "- `summary`: tóm tắt cô đọng 2-4 câu phần `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]` (nếu không có tin mới thì tóm tắt ngắn trạng thái hiện tại và ghi rõ chưa có tin mới).\n"
                . "- `stage_updates`: đánh giá đúng 3 chặng (`collect_customer_info`, `consult_and_close`, `after_sales_care`).\n"
                . "- `next_actions`: đề xuất 2-3 hành động cụ thể bám sát chặng đang cần hoàn thành tiếp theo.";
        } else {
            $isFirstOutboundReply = ! $conversation->messages()
                ->where('direction', MessageDirection::Outbound->value)
                ->exists();
            $firstGreeting = $this->config->firstReplyGreeting($channel);

            $greetingHint = '';
            if ($firstGreeting !== null) {
                $greetingHint = $isFirstOutboundReply
                    ? " Đây là lượt phản hồi ĐẦU TIÊN của shop với khách hàng này (trước đó chưa có tin AI hay nhân viên trả lời): hãy mở đầu bằng cách diễn đạt tự nhiên, linh hoạt tương tự câu chào mẫu sau (tự điều chỉnh xưng hô và giọng điệu cho khớp với WritingStyle hiện tại, không rập khuôn từng chữ): \"{$firstGreeting}\", sau đó trả lời thẳng vào nội dung khách hỏi trong cùng 1 tin nhắn."
                    : ' Hội thoại này đã có phản hồi trước đó từ shop, hãy trả lời tiếp mạch tự nhiên và không lặp lại lời chào giới thiệu bản thân.';
            }

            $latestMsg = $windowBundle['all']->last();
            $latestPayload = $latestMsg instanceof InboxMessage && is_array($latestMsg->platform_payload_json)
                ? $latestMsg->platform_payload_json
                : [];
            $ownerSummonHint = $isGroup && (($latestPayload['sender_role'] ?? null) === 'owner')
                ? ' Lưu ý: tin mới nhất là Chủ shop vừa @tag gọi trực tiếp bạn vào nhóm — hãy trả lời thẳng cho khách hàng trong nhóm theo yêu cầu của Chủ shop và câu hỏi của khách trước đó (không chỉ đáp "dạ vâng" với Chủ shop).'
                : '';

            $sections[] = "## YÊU CẦU\n"
                . "Hãy trả về JSON chuẩn theo schema gồm `reply_text`, `summary`, `stage_updates` và `next_actions`:\n"
                . "- `reply_text`: soạn **1 câu trả lời trực tiếp, tự nhiên nhất gửi cho khách hàng** ngay sau tin nhắn mới nhất ở trên.{$ownerSummonHint}{$greetingHint}{$updateContactHint} Nếu cần kiểm tra thêm mẫu câu trả lời cũ hãy gọi `omni_inbox.search_approved_qa`; nếu ngoài khả năng xử lý hãy gọi `omni_inbox.escalate_to_staff`.\n"
                . "- `summary`: tóm tắt cô đọng 2-4 câu diễn biến mới trong phần `[PHÁT SINH KHI NHÂN VIÊN CHƯA XEM]`.\n"
                . "- `stage_updates`: cập nhật trạng thái hoàn thành 3 chặng bộ sườn.\n"
                . "- `next_actions`: đề xuất 2-3 hành động cụ thể bám sát chặng còn thiếu trong Bộ sườn 3 chặng.";
        }

        return implode("\n\n", $sections);
    }

    /**
     * CHỨC NĂNG: Định dạng 1 dòng lịch sử tin nhắn (kèm vai trò người gửi trong Nhóm & đính kèm/sticker).
     * INPUT: InboxMessage $m, bool $isGroup. OUTPUT: string.
     */
    protected function formatTranscriptLine(InboxMessage $m, bool $isGroup = false): string
    {
        $payload = is_array($m->platform_payload_json) ? $m->platform_payload_json : [];
        $senderRole = trim((string) ($payload['sender_role'] ?? ''));
        $senderName = trim((string) ($payload['sender_name'] ?? ''));

        if ($m->direction === MessageDirection::Inbound->value) {
            $role = ($isGroup && $senderName !== '') ? "Khách - {$senderName}" : 'Khách';
        } elseif ($m->direction === MessageDirection::Outbound->value) {
            if ($m->sender_type === MessageSenderType::AiAuto->value || $senderRole === 'assistant') {
                $role = $isGroup ? 'Trợ lý AI' : 'AI';
            } elseif ($senderRole === 'owner') {
                $role = $senderName !== '' ? "Chủ shop - {$senderName}" : 'Chủ shop';
            } else {
                $role = ($isGroup && $senderName !== '') ? "Nhân viên - {$senderName}" : 'Nhân viên';
            }
        } else {
            $role = (string) $m->direction;
        }

        $time = $m->sent_at ? $m->sent_at->format('d/m H:i') : '';
        $body = trim((string) $m->content);
        $attSummary = $this->summarizeMessageAttachments($m);
        if ($attSummary !== '') {
            $body = $body !== '' ? "{$body} {$attSummary}" : $attSummary;
        }

        return "- [{$time}] {$role}: {$body}";
    }

    /**
     * CHỨC NĂNG: Giải mã đầu ra Structured Output từ Agent (có fallback JSON trong text hoặc text thuần).
     * INPUT: AgentRunResultDto $result, bool $analysisOnly.
     * OUTPUT: array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array<string, string>>, structured: bool}.
     *
     * @return array{reply_text: string, summary: string, stage_updates: array<string, bool>, next_actions: list<array{title: string, stage_key: string, category: string, priority: string}>, structured: bool}
     */
    protected function parseAgentOutput(AgentRunResultDto $result, bool $analysisOnly): array
    {
        $data = is_array($result->structuredData) && $result->structuredData !== []
            ? $result->structuredData
            : $this->tryDecodeJsonText($result->text);

        if (! is_array($data)) {
            return [
                'reply_text'    => $analysisOnly ? '' : trim($result->text),
                'summary'       => $analysisOnly ? trim($result->text) : '',
                'stage_updates' => [],
                'next_actions'  => [],
                'structured'    => false,
            ];
        }

        $replyText = trim((string) ($data['reply_text'] ?? ''));
        if (! $analysisOnly && $replyText === '' && ! array_key_exists('reply_text', $data)) {
            $replyText = trim($result->text);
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
            'reply_text'    => $analysisOnly ? '' : $replyText,
            'summary'       => $summary,
            'stage_updates' => $stageUpdates,
            'next_actions'  => $nextActions,
            'structured'    => true,
        ];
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
     * CHỨC NĂNG: Dựng mảng cột `ai_insights_json` & `work_checklist_json` để lưu đồng thời xuống DB.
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
        $updates = [];

        if ($parsed['summary'] !== '' || $parsed['next_actions'] !== []) {
            $updates['ai_insights_json'] = [
                'summary'                => $parsed['summary'],
                'next_actions'           => $parsed['next_actions'],
                'checkpoint_message_id'  => $windowMeta['checkpoint_message_id'] ?? null,
                'window_from_message_id' => $windowMeta['window_from_message_id'] ?? null,
                'window_to_message_id'   => $windowMeta['window_to_message_id'] ?? null,
                'window_from_at'         => $windowMeta['window_from_at'] ?? null,
                'window_to_at'           => $windowMeta['window_to_at'] ?? null,
                'delta_messages_count'   => (int) ($windowMeta['delta_messages_count'] ?? 0),
                'customer_delta_count'   => (int) ($windowMeta['customer_delta_count'] ?? 0),
                'ai_delta_count'         => (int) ($windowMeta['ai_delta_count'] ?? 0),
                'updated_at'             => now()->toIso8601String(),
                'execution_id'           => $result->executionId,
                'ai_run_id'              => $result->aiRunId,
            ];
        }

        if ($parsed['stage_updates'] !== []) {
            $updates['work_checklist_json'] = $this->workChecklist->mergeAiStageUpdates(
                $conversation,
                $parsed['stage_updates'],
            );
        }

        return $updates;
    }

    /**
     * CHỨC NĂNG: Tóm tắt đính kèm trong lịch sử chat theo đúng loại (Sticker / Hình ảnh / Tệp)
     * để AI không nhầm Sticker biểu cảm thành ảnh mẫu sản phẩm khách gửi.
     * INPUT: InboxMessage $message. OUTPUT: string.
     */
    protected function summarizeMessageAttachments(InboxMessage $message): string
    {
        $attachments = is_array($message->attachments_json) ? $message->attachments_json : [];
        $isInbound = $message->direction === MessageDirection::Inbound->value;

        $stickerCount = 0;
        $seenStickers = [];
        $imageCount = 0;
        $fileCount = 0;
        $contactCards = [];

        foreach ($attachments as $att) {
            if (! is_array($att)) {
                continue;
            }

            $type = strtolower((string) ($att['type'] ?? ''));
            $isSticker = $type === MessageType::Sticker->value
                || ! empty($att['sticker_id'])
                || $message->message_type === MessageType::Sticker->value;

            if ($isSticker) {
                $key = ! empty($att['sticker_id'])
                    ? 'id:' . (string) $att['sticker_id']
                    : (! empty($att['url']) ? 'url:' . (string) $att['url'] : 'idx:' . $stickerCount);
                if (! isset($seenStickers[$key])) {
                    $seenStickers[$key] = true;
                    $stickerCount++;
                }

                continue;
            }

            $attUrl = strtolower(trim((string) ($att['url'] ?? '')));
            $attTitle = trim((string) ($att['title'] ?? ''));
            $isContactCard = $type === 'contact_card'
                || ($attUrl === 'https://zaloapp.com' && $attTitle !== '');

            if ($isContactCard) {
                $cardLabel = $attTitle !== '' ? $attTitle : trim((string) ($message->content ?? 'Danh thiếp Zalo'));
                $phone = trim((string) ($att['phone'] ?? ''));
                $contactCards[] = $phone !== '' ? "{$cardLabel} (SĐT: {$phone})" : $cardLabel;
            } elseif ($type === MessageType::Image->value || $type === 'gif') {
                $imageCount++;
            } else {
                $fileCount++;
            }
        }

        if ($stickerCount === 0 && $imageCount === 0 && $fileCount === 0 && $contactCards === []) {
            if ($message->message_type === MessageType::Sticker->value) {
                $stickerCount = 1;
            } elseif ($message->message_type === MessageType::Image->value) {
                $imageCount = 1;
            } elseif ($message->message_type === MessageType::File->value) {
                $fileCount = 1;
            }
        }

        $parts = [];
        foreach ($contactCards as $cardLabel) {
            $parts[] = $isInbound
                ? "[Khách gửi Danh thiếp liên hệ Zalo: {$cardLabel} — KHÔNG phải tệp thiết kế hay logo]"
                : "[Đã gửi Danh thiếp liên hệ Zalo: {$cardLabel}]";
        }
        if ($stickerCount > 0) {
            $parts[] = $isInbound
                ? '[Khách gửi Sticker biểu cảm — KHÔNG phải ảnh mẫu sản phẩm]'
                : '[Đã gửi Sticker]';
        }
        if ($imageCount > 0) {
            $parts[] = $isInbound
                ? "[Khách gửi {$imageCount} hình ảnh]"
                : "[Đính kèm {$imageCount} hình ảnh]";
        }
        if ($fileCount > 0) {
            $parts[] = "[Đính kèm {$fileCount} tệp tin]";
        }

        return implode(' ', $parts);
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
}
