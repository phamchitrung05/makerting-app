<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\Contracts\WorkflowTurnClassifierContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\OmniInbox\Ai\Memory\AgentMemoryAssembler;
use Modules\OmniInbox\Contracts\TypingIndicatorDriverContract;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\RunShadowWorkflowJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\InboxWorkflowChannelResponder;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Models\WritingProfile;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cầu nối điều phối giữa `ConversationAiOrchestrator`
 * và `Modules/AiWorkflow` (`WorkflowDispatchBridge`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: __construct(), resolveTargetWorkflowId(),
 * dispatchShadow(), dispatchLive(), buildBasePayload(), classifyOwnerSummonTurn(),
 * isDirectOwnerOrderCommand(), extractLatestCustomerMessageText(),
 * hasCustomerInboundAttachments(), isStickerOnlyCustomerTurn(),
 * collectWorkflowTurnMessages(), isStaffMessage(), isNonStickerAttachment().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): kênh/hội thoại/cụm tin → quyết định và kết quả Workflow.
 * SIDE EFFECT: Điều phối qua Core contract; hủy run/đặt thời gian nghỉ khi nhường người thật.
 * =====================================================================
 */
class WorkflowDispatchBridge
{
    /** Lưu đúng một lượt để resolve và dispatch không gọi AI lặp; khóa gồm ID và nội dung tin. */
    private ?array $lastOwnerTurn = null;

    /** INPUT: Cấu hình, bộ nhớ, typing và classifier tùy chọn. OUTPUT: Cầu nối tương thích constructor cũ. */
    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly AgentMemoryAssembler $memoryAssembler,
        protected readonly TypingIndicatorCoordinator $typingCoordinator,
        private readonly ?WorkflowTurnClassifierContract $turnClassifier = null,
    ) {}

    /**
     * CHỨC NĂNG: Phân giải `workflow_id` áp dụng cho lượt chat hiện tại.
     * Nếu Chủ shop `@tag` ra lệnh lên đơn/xuất báo giá trực tiếp (Tình huống B),
     * tự hủy phiên Workflow đang chờ và trả `null` để đi thẳng xuống Agent kênh full tool.
     * INPUT: Kênh, hội thoại, cụm tin và các cờ. OUTPUT: ID Workflow hoặc null; SIDE EFFECT: có thể hủy run.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function resolveTargetWorkflowId(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        bool $analysisOnly,
        bool $hasBossDirective,
        ?string $overrideAgentCode,
        bool $hasPendingOwnerSummon,
    ): ?int {
        if (
            $analysisOnly
            || $hasBossDirective
            || trim((string) ($overrideAgentCode ?? '')) !== ''
            || $conversation->isTrainingRoom()
            || $conversation->isExecutiveRoom()
        ) {
            return null;
        }

        $assignedWorkflowId = $this->config->workflowId($channel);
        if ($assignedWorkflowId === null || ! app()->bound(WorkflowDispatcherContract::class)) {
            return null;
        }

        $classified = $hasPendingOwnerSummon ? $this->classifyOwnerSummonTurn($windowBundle, $assignedWorkflowId, $conversation) : null;
        if (($classified['decision'] ?? null) === WorkflowTurnClassifierContract::DECISION_DIRECT_AGENT_TAKEOVER) {
            if ($this->config->workflowMode($channel) !== 'shadow') {
                app(WorkflowDispatcherContract::class)->cancelActiveRuns(
                    InboxWorkflowChannelResponder::CHANNEL_TYPE,
                    (int) $conversation->id,
                    'Chủ shop @tag tiếp quản lên đơn / xuất báo giá trực tiếp.',
                );
            }

            return null;
        }

        return $assignedWorkflowId;
    }

    /**
     * CHỨC NĂNG: Đẩy phiên chạy ngầm đối chiếu Shadow Mode (`isShadow = true`) sang queue nền
     * mà không làm trễ câu trả lời thực tế của Agent kênh tự do.
     * INPUT: Workflow, kênh, hội thoại và ngữ cảnh. OUTPUT: Không có; SIDE EFFECT: dispatch job Shadow.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function dispatchShadow(
        int $workflowId,
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        ?int $actingUserId,
        bool $replyWindowOpen,
        ?string $replyWindowReason,
        bool $hasPendingOwnerSummon = false,
    ): void {
        try {
            if ($this->isStickerOnlyCustomerTurn($windowBundle, $hasPendingOwnerSummon)) {
                return;
            }

            $base = $this->buildBasePayload(
                channel: $channel,
                conversation: $conversation,
                windowBundle: $windowBundle,
                writingProfile: $writingProfile,
                visualStyle: $visualStyle,
                replyWindowOpen: $replyWindowOpen,
                replyWindowReason: $replyWindowReason,
                hasPendingOwnerSummon: $hasPendingOwnerSummon,
                forceDraftOnly: true,
            );

            $dto = new WorkflowDispatchInputDto(
                triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
                correlationType: InboxWorkflowChannelResponder::CHANNEL_TYPE,
                correlationId: (int) $conversation->id,
                workflowId: $workflowId,
                userId: $actingUserId,
                messageText: $base['message_text'],
                payload: $base['payload'],
                isSandbox: false,
                isShadow: true,
            );

            RunShadowWorkflowJob::dispatch($dto->toArray());
        } catch (Throwable) {
            // Không bao giờ để lỗi Shadow Mode ảnh hưởng luồng chat chính.
        }
    }

    /**
     * CHỨC NĂNG: Ủy quyền lượt hội thoại thực tế (`live`) sang `Modules/AiWorkflow`.
     * INPUT: Workflow, hội thoại, driver và ngữ cảnh. OUTPUT: Kết quả kèm cấu hình ảnh; SIDE EFFECT: dispatch/hủy run, pause và event UI.
     *
     * @param  array<string, mixed>  $windowBundle
     * @param  ?Closure(InboxConversation): void  $afterCompleteCallback
     * @return array<string, mixed>
     */
    public function dispatchLive(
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
        ?Closure $afterCompleteCallback = null,
    ): array {
        if ($hasPendingOwnerSummon
            && $this->classifyOwnerSummonTurn($windowBundle, $workflowId, $conversation)['decision'] === WorkflowTurnClassifierContract::DECISION_PAUSE_FOR_HUMAN) {
            DB::transaction(function () use ($conversation, $channel): void {
                app(WorkflowDispatcherContract::class)->cancelActiveRuns(
                    InboxWorkflowChannelResponder::CHANNEL_TYPE, (int) $conversation->id, 'Chủ shop yêu cầu tạm dừng để người thật xử lý.',
                );
                $conversation->update(['ai_paused_until' => now()->addMinutes($this->config->humanPauseMinutes($channel))]);
            });
            ConversationUpdated::dispatch($conversation->fresh() ?? $conversation, null, 'workflow_updated');
            return ['status' => 'skipped', 'reason' => 'owner_requested_human_pause', 'workflow_id' => $workflowId];
        }
        $forceDraft = $forceDraftOnly
            || $conversation->ai_mode !== ConversationAiMode::AiAuto->value
            || ! $replyWindowOpen;

        // Khách chỉ thả Sticker (không chữ, không ảnh/tệp thật) và không có lệnh chủ shop:
        // bỏ qua êm để không đánh thức / đẩy phiên Workflow đang chờ sang nhánh `escalate` oan.
        if (! $forceDraftOnly && $this->isStickerOnlyCustomerTurn($windowBundle, $hasPendingOwnerSummon)) {
            return [
                'status'      => 'skipped',
                'reason'      => 'sticker_only_turn',
                'workflow_id' => $workflowId,
            ];
        }

        $base = $this->buildBasePayload(
            channel: $channel,
            conversation: $conversation,
            windowBundle: $windowBundle,
            writingProfile: $writingProfile,
            visualStyle: $visualStyle,
            replyWindowOpen: $replyWindowOpen,
            replyWindowReason: $replyWindowReason,
            hasPendingOwnerSummon: $hasPendingOwnerSummon,
            forceDraftOnly: $forceDraft,
        );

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

        $imageModelTarget = $this->config->resolveImageAiModelTarget();
        $livePayload = array_merge($base['payload'], array_filter([
            'initiated_manual_draft'  => $forceDraftOnly,
            'expected_debounce_token' => $expectedDebounceToken,
            'double_check_after_llm'  => $this->config->doubleCheckAfterLlm(),
            'conversation_context'    => $conversationContext,
            'context_variables'       => array_filter([
                'inbox_conversation_id'  => (int) $conversation->id,
                'inbox_channel_id'       => (int) $channel->id,
                'channel_agent_code'     => $base['channel_agent_code'],
                'ai_persona_name'        => $base['persona_name'],
                'writing_profile_id'     => $writingProfile?->id,
                'visual_style_id'        => $visualStyle?->id,
                'ai_auto_generate_image' => $autoImageAllowed,
                'preferred_image_folder' => 'omni-inbox',
                'preferred_image_provider' => $imageModelTarget['provider_key'],
                'preferred_image_model' => $imageModelTarget['model_id'],
            ], static fn (mixed $v): bool => $v !== null),
        ], static fn (mixed $v): bool => $v !== null));

        $aiTimeoutSeconds = $this->config->aiTimeoutSeconds();
        $shouldShowTyping = ! $forceDraft && $driver instanceof TypingIndicatorDriverContract;
        $typingState = $shouldShowTyping
            ? $this->typingCoordinator->start($channel, $conversation, $driver, $aiTimeoutSeconds)
            : ['active' => false, 'token' => null];

        $dto = new WorkflowDispatchInputDto(
            triggerType: WorkflowDispatchInputDto::TRIGGER_INBOX_MESSAGE,
            correlationType: InboxWorkflowChannelResponder::CHANNEL_TYPE,
            correlationId: (int) $conversation->id,
            workflowId: $workflowId,
            userId: $actingUserId,
            messageText: $base['message_text'],
            payload: $livePayload,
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
            $mode = (string) ($rep['mode'] ?? '');
            if ($mode === 'sent') {
                $hasSent = true;
            } elseif ($mode === 'draft') {
                $hasDraft = true;
            } elseif ($mode === 'skipped' && $skippedReason === null) {
                $skippedReason = (string) ($rep['reason'] ?? 'reply_skipped');
            }
        }

        $sendTypingOff = ! $hasSent;
        if (! $hasSent && ! $hasDraft && $skippedReason === 'debounce_superseded_after_llm') {
            $sendTypingOff = $this->config->singleWorkerPerConversation();
        }

        $this->typingCoordinator->stop($channel, $conversation, $driver, $typingState, sendTypingOff: $sendTypingOff);
        ConversationUpdated::dispatch($conversation->fresh() ?? $conversation, null, 'workflow_updated');

        if ($afterCompleteCallback !== null) {
            $afterCompleteCallback($conversation);
        }

        $status = match (true) {
            $hasSent                => 'auto_sent',
            $hasDraft               => 'draft_saved',
            $skippedReason !== null => 'skipped',
            default                 => 'workflow_dispatched',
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
     * CHỨC NĂNG: Dựng phần payload cơ sở dùng chung giữa `dispatchShadow()` và `dispatchLive()`,
     * loại bỏ hoàn toàn việc sao chép khối metadata kênh/khách hàng ở 2 nơi.
     * INPUT: Kênh, hội thoại, cụm tin, persona/cờ. OUTPUT: Payload có ID hội thoại thật; SIDE EFFECT: đọc ngữ cảnh.
     *
     * @param  array<string, mixed>  $windowBundle
     * @return array{message_text: ?string, channel_agent_code: string, persona_name: ?string, payload: array<string, mixed>}
     */
    protected function buildBasePayload(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $windowBundle,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        bool $replyWindowOpen,
        ?string $replyWindowReason,
        bool $hasPendingOwnerSummon,
        bool $forceDraftOnly,
    ): array {
        $latestMessageText = $this->extractLatestCustomerMessageText($windowBundle, $hasPendingOwnerSummon);
        $hasCustomerAttachments = $this->hasCustomerInboundAttachments($windowBundle, $hasPendingOwnerSummon);
        $channelAgentCode = $this->config->agentPresetKey($channel);
        $personaName = $this->config->aiPersonaName($channel);
        $compactContext = $this->memoryAssembler->buildWorkflowCompactContext($channel, $conversation, $windowBundle);

        $payload = array_filter([
            'force_draft_only'             => $forceDraftOnly,
            'is_owner_summon'              => $hasPendingOwnerSummon ? true : null,
            'speaker_role'                 => $hasPendingOwnerSummon ? 'owner_staff' : 'customer',
            'has_customer_attachments'     => $hasCustomerAttachments,
            'has_confirmed_order'          => app(ConfirmedOrderSignalResolver::class)->hasConfirmedOrder($conversation) ? true : null,
            'inbox_channel_id'             => (int) $channel->id,
            'inbox_conversation_id'        => (int) $conversation->id,
            'channel_name'                 => (string) $channel->name,
            'channel_group_id'             => $channel->channel_group_id ? (int) $channel->channel_group_id : null,
            'platform'                     => (string) $channel->platform,
            'channel_agent_code'           => $channelAgentCode,
            'ai_persona_name'              => $personaName,
            'writing_profile_id'           => $writingProfile?->id,
            'visual_style_id'              => $visualStyle?->id,
            'reply_window_open'            => $replyWindowOpen,
            'reply_window_reason'          => $replyWindowReason,
            'conversation_history_compact' => $compactContext,
            'contact'                      => [
                'id'    => $conversation->contact?->id ? (int) $conversation->contact->id : null,
                'name'  => $conversation->contact?->display_name,
                'phone' => $conversation->contact?->phone,
                'email' => $conversation->contact?->email,
            ],
        ], static fn (mixed $v): bool => $v !== null);

        return [
            'message_text'       => $latestMessageText !== '' ? $latestMessageText : null,
            'channel_agent_code' => $channelAgentCode,
            'persona_name'       => $personaName,
            'payload'            => $payload,
        ];
    }

    /** INPUT: Cụm tin. OUTPUT: Có tiếp quản trực tiếp; SIDE EFFECT: ủy quyền classifier qua Core. */
    public function isDirectOwnerOrderCommand(array $windowBundle): bool
    {
        return $this->classifyOwnerSummonTurn($windowBundle)['decision'] === WorkflowTurnClassifierContract::DECISION_DIRECT_AGENT_TAKEOVER;
    }

    /** INPUT: Cụm tin và ID/ngữ cảnh Workflow tùy chọn. OUTPUT: decision/reason; SIDE EFFECT: gọi classifier một lần/lượt. */
    public function classifyOwnerSummonTurn(array $windowBundle, ?int $workflowId = null, ?InboxConversation $conversation = null): array
    {
        $messages = $this->collectWorkflowTurnMessages($windowBundle, isOwnerSummon: true);
        $staffTexts = [];
        $messageIds = [];

        foreach ($messages as $msg) {
            $isStaff = $this->isStaffMessage($msg);
            if (! $isStaff) {
                continue;
            }

            $text = trim((string) ($msg->content ?? ''));
            if ($text !== '') {
                $staffTexts[] = $text;
                $messageIds[] = $msg->id ?? spl_object_id($msg);
            }
        }

        if ($staffTexts === []) {
            return ['decision' => WorkflowTurnClassifierContract::DECISION_CONTINUE_WORKFLOW, 'reason' => 'no_staff_directive'];
        }
        $key = [$workflowId, $conversation?->id, $messageIds, $staffTexts];
        if (($this->lastOwnerTurn['key'] ?? null) === $key) {
            return $this->lastOwnerTurn['result'];
        }
        $classifier = $this->turnClassifier ?? (app()->bound(WorkflowTurnClassifierContract::class) ? app(WorkflowTurnClassifierContract::class) : null);
        $summary = $conversation && app()->bound(WorkflowDispatcherContract::class)
            ? app(WorkflowDispatcherContract::class)->findActiveRunSummary(InboxWorkflowChannelResponder::CHANNEL_TYPE, (int) $conversation->id) : null;
        $context = ['workflow_id' => $workflowId, 'workflow_name' => $summary['workflow_name'] ?? null,
            'current_node_id' => $summary['current_node_id'] ?? null, 'has_active_run' => $summary !== null];
        if ($summary === null && $workflowId !== null && app()->bound(WorkflowDispatcherContract::class)) {
            $selected = collect(app(WorkflowDispatcherContract::class)->listSelectableWorkflows())->firstWhere('id', $workflowId);
            $context['workflow_name'] = $selected['name'] ?? null;
        }
        $result = $classifier?->classifyOwnerSummonDirective(implode("\n", $staffTexts), $context)
            ?? ['decision' => WorkflowTurnClassifierContract::DECISION_CONTINUE_WORKFLOW, 'reason' => 'classifier_unavailable'];
        $this->lastOwnerTurn = ['key' => $key, 'result' => $result];

        return $result;
    }

    /**
     * CHỨC NĂNG: Trích nội dung cụm tin nhắn mới nhất để truyền vào Workflow
     * (gắn nhãn rõ vai trò khi Chủ shop `@tag` bổ sung thông số).
     * INPUT: Cụm tin và cờ gọi bot. OUTPUT: Văn bản có nhãn vai trò/ảnh, nhận cả sender_role=owner.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function extractLatestCustomerMessageText(array $windowBundle, bool $isOwnerSummon = false): string
    {
        $messages = $this->collectWorkflowTurnMessages($windowBundle, $isOwnerSummon);

        $parts = [];
        foreach ($messages as $msg) {
            $isStaff = $this->isStaffMessage($msg);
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
     * CHỨC NĂNG: Kiểm tra cụm tin nhắn lượt hiện tại có kèm ảnh/tệp mẫu thật hay không
     * (loại trừ `sticker` để tránh khách chỉ thả icon bị hiểu nhầm là gửi ảnh thiết kế).
     * INPUT: Cụm tin và cờ gọi bot. OUTPUT: Có ảnh/tệp thật.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function hasCustomerInboundAttachments(array $windowBundle, bool $isOwnerSummon = false): bool
    {
        $messages = $this->collectWorkflowTurnMessages($windowBundle, $isOwnerSummon);

        foreach ($messages as $msg) {
            foreach ((array) ($msg->attachments_json ?? []) as $att) {
                if ($this->isNonStickerAttachment($att, $msg)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Kiểm tra cụm tin mới nhất của khách có phải thuần Sticker
     * (không văn bản, không ảnh/tệp thật) để bỏ qua êm không kích hoạt/resume Workflow.
     * INPUT: Cụm tin và cờ gọi bot. OUTPUT: Có phải lượt sticker độc lập.
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function isStickerOnlyCustomerTurn(array $windowBundle, bool $isOwnerSummon = false): bool
    {
        if ($isOwnerSummon) {
            return false;
        }

        $messages = $this->collectWorkflowTurnMessages($windowBundle, false);
        if ($messages->isEmpty()) {
            return false;
        }

        $hasAnySticker = false;
        foreach ($messages as $msg) {
            if (trim((string) ($msg->content ?? '')) !== '') {
                return false;
            }

            $attachments = (array) ($msg->attachments_json ?? []);
            foreach ($attachments as $att) {
                if ($this->isNonStickerAttachment($att, $msg)) {
                    return false;
                }
                $hasAnySticker = true;
            }

            if ((string) ($msg->message_type ?? '') === MessageType::Sticker->value) {
                $hasAnySticker = true;
            }
        }

        return $hasAnySticker;
    }

    /**
     * CHỨC NĂNG: Gom danh sách tin nhắn đại diện cho lượt kích hoạt Workflow hiện tại.
     * INPUT: Cụm tin/cờ gọi bot. OUTPUT: Collection tin hiện tại, thống nhất nhận diện Chủ shop từ payload.
     *
     * - Lượt khách bình thường (`$isOwnerSummon = false`): duyệt ngược từ tin mới nhất lên trên
     *   `$windowBundle['all']` và dừng ngay khi gặp tin `ai_auto`, `staff` hoặc `system` để
     *   TUYỆT ĐỐI không lôi lại tin khách cũ đã được AI trả lời trước đó (dù nhân viên chưa mở xem).
     *
     * @param  array<string, mixed>  $windowBundle
     * @return Collection<int, mixed>
     */
    public function collectWorkflowTurnMessages(array $windowBundle, bool $isOwnerSummon = false): Collection
    {
        $all = $windowBundle['all'] ?? collect();

        if ($isOwnerSummon) {
            $turn = collect();

            foreach ($all->reverse() as $msg) {
                $senderType = (string) ($msg->sender_type ?? '');
                if (! $this->isStaffMessage($msg) && in_array($senderType, [MessageSenderType::AiAuto->value, MessageSenderType::System->value], true)) {
                    break;
                }
                $turn->push($msg);
            }

            if ($turn->isNotEmpty()) {
                return $turn->reverse()->values();
            }

            $lastStaff = $all->reverse()->first(
                fn ($m): bool => $this->isStaffMessage($m),
            );
            if ($lastStaff !== null) {
                return collect([$lastStaff]);
            }
        }

        if ($all instanceof Collection && $all->isNotEmpty()) {
            $turn = collect();
            foreach ($all->reverse() as $msg) {
                $direction = (string) ($msg->direction ?? '');
                $senderType = (string) ($msg->sender_type ?? '');

                if (
                    $direction !== 'inbound'
                    || $this->isStaffMessage($msg)
                    || in_array($senderType, [
                        MessageSenderType::AiAuto->value,
                        MessageSenderType::Staff->value,
                        MessageSenderType::System->value,
                    ], true)
                ) {
                    break;
                }

                $turn->push($msg);
            }

            if ($turn->isNotEmpty()) {
                return $turn->reverse()->values();
            }

            $lastInbound = $all->reverse()->first(fn ($m): bool => (string) ($m->direction ?? '') === 'inbound' && ! $this->isStaffMessage($m));

            return $lastInbound !== null ? collect([$lastInbound]) : collect();
        }

        $unseen = $windowBundle['unseen'] ?? collect();

        return $unseen->filter(fn ($m): bool => (string) ($m->direction ?? '') === 'inbound' && ! $this->isStaffMessage($m))->values();
    }

    /** INPUT: Tin nhắn. OUTPUT: Có phải nhân viên gửi ra hoặc Chủ shop được đánh dấu trong payload. */
    private function isStaffMessage(mixed $message): bool
    {
        $payload = is_array($message->platform_payload_json ?? null) ? $message->platform_payload_json : [];

        return ($payload['sender_role'] ?? null) === 'owner'
            || ((string) ($message->direction ?? '') === 'outbound'
                && (string) ($message->sender_type ?? '') === MessageSenderType::Staff->value);
    }

    /**
     * CHỨC NĂNG: Phân biệt tệp đính kèm thật (ảnh/PDF/file) với Sticker/biểu cảm Zalo/Messenger.
     * INPUT: Attachment và tin chứa nó. OUTPUT: Có phải tệp thật.
     */
    protected function isNonStickerAttachment(mixed $attachment, mixed $message): bool
    {
        if (! is_array($attachment)) {
            return false;
        }

        $type = strtolower(trim((string) ($attachment['type'] ?? '')));
        if ($type === MessageType::Sticker->value || ! empty($attachment['sticker_id'])) {
            return false;
        }

        if ((string) ($message->message_type ?? '') === MessageType::Sticker->value && $type === '') {
            return false;
        }

        return true;
    }
}
