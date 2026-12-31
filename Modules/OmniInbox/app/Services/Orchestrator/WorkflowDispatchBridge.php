<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Closure;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\WorkflowDispatcherContract;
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
 * Đóng gói toàn bộ nghiệp vụ tích hợp Workflow của OmniInbox:
 * 1. Xác định kênh có đủ điều kiện chạy Workflow hay không, bao gồm phân
 *    tách Tình huống A (Chủ shop bổ sung thông số -> vào Workflow) và
 *    Tình huống B (Chủ shop `@tag` ra lệnh lên đơn/xuất báo giá trực tiếp ->
 *    hủy phiên Workflow đang mở để bàn giao thẳng cho Agent kênh full tool).
 * 2. Dùng chung 1 bộ dựng payload gốc (`buildBasePayload()`) cho cả
 *    chế độ `live` lẫn `shadow` (chạy ngầm đối chiếu trên queue nền).
 * 3. Bóc tách cụm tin nhắn lượt kích hoạt (`collectWorkflowTurnMessages()`,
 *    `extractLatestCustomerMessageText()`, `hasCustomerInboundAttachments()`).
 * =====================================================================
 */
class WorkflowDispatchBridge
{
    private const DIRECT_OWNER_ORDER_KEYWORDS = [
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
        'ảnh đơn đặt hàng',
        'anh don dat hang',
        'đơn đặt hàng',
        'don dat hang',
        'phiếu đơn hàng',
        'phieu don hang',
        'gửi đơn hàng',
        'gui don hang',
        'gởi đơn hàng',
        'goi don hang',
        'gửi đơn',
        'gui don',
        'gởi đơn',
        'goi don',
        'xuất đơn',
        'xuat don',
        'phiếu báo giá',
        'phieu bao gia',
        'gửi phiếu',
        'gui phieu',
        'gởi phiếu',
        'goi phieu',
        'in đơn',
        'in don',
    ];

    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly AgentMemoryAssembler $memoryAssembler,
        protected readonly TypingIndicatorCoordinator $typingCoordinator,
    ) {}

    /**
     * CHỨC NĂNG: Phân giải `workflow_id` áp dụng cho lượt chat hiện tại.
     * Nếu Chủ shop `@tag` ra lệnh lên đơn/xuất báo giá trực tiếp (Tình huống B),
     * tự hủy phiên Workflow đang chờ và trả `null` để đi thẳng xuống Agent kênh full tool.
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

        if ($hasPendingOwnerSummon && $this->isDirectOwnerOrderCommand($windowBundle)) {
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

    /**
     * CHỨC NĂNG: Nhận diện tin nhắn `@tag` gần nhất của Chủ shop / Nhân viên có phải là lệnh
     * tiếp quản lên đơn / tạo đơn nháp / xuất báo giá trực tiếp hay không (Tình huống B).
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function isDirectOwnerOrderCommand(array $windowBundle): bool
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

        foreach (self::DIRECT_OWNER_ORDER_KEYWORDS as $keyword) {
            if (str_contains($haystack, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Trích nội dung cụm tin nhắn mới nhất để truyền vào Workflow
     * (gắn nhãn rõ vai trò khi Chủ shop `@tag` bổ sung thông số).
     *
     * @param  array<string, mixed>  $windowBundle
     */
    public function extractLatestCustomerMessageText(array $windowBundle, bool $isOwnerSummon = false): string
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
     * CHỨC NĂNG: Kiểm tra cụm tin nhắn lượt hiện tại có kèm ảnh/tệp mẫu thật hay không
     * (loại trừ `sticker` để tránh khách chỉ thả icon bị hiểu nhầm là gửi ảnh thiết kế).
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

        if ($all instanceof Collection && $all->isNotEmpty()) {
            $turn = collect();
            foreach ($all->reverse() as $msg) {
                $direction = (string) ($msg->direction ?? '');
                $senderType = (string) ($msg->sender_type ?? '');

                if (
                    $direction !== 'inbound'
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

            $lastInbound = $all->reverse()->first(static fn ($m): bool => (string) ($m->direction ?? '') === 'inbound');

            return $lastInbound !== null ? collect([$lastInbound]) : collect();
        }

        $unseen = $windowBundle['unseen'] ?? collect();

        return $unseen->filter(static fn ($m): bool => (string) ($m->direction ?? '') === 'inbound')->values();
    }

    /**
     * CHỨC NĂNG: Phân biệt tệp đính kèm thật (ảnh/PDF/file) với Sticker/biểu cảm Zalo/Messenger.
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
