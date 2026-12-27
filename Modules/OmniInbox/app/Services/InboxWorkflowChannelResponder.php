<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Modules\Core\Contracts\WorkflowChannelResponderContract;
use Modules\OmniInbox\Adapters\InboxEscalationTaskCenterAdapter;
use Modules\OmniInbox\Ai\Memory\ConversationWindowMemory;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Orchestrator\AiReplyPostProcessor;
use Modules\OmniInbox\Services\Orchestrator\OutboundBubbleSplitter;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Modules\WritingStyle\Models\WritingProfile;
use Modules\WritingStyle\Services\WritingProfileSnapshotService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phản hồi ngược từ `AiWorkflow` về kênh chat `OmniInbox`
 * (`InboxWorkflowChannelResponder`, implement `WorkflowChannelResponderContract`).
 * =====================================================================
 *
 * Bảo đảm kiến trúc 1 chiều (Tầng 4 -> Tầng 0 `Core` Contracts):
 * - Gửi tin/ảnh PNG báo giá ra Zalo/Messenger (tôn trọng tách bong bóng,
 *   `@mention` nhóm chat, cửa sổ 24h/48h và chế độ `ai_mode` của kênh).
 * - Lưu nháp `pending_ai_draft_text` khi chế độ `ai_draft`, `draft_for_approval`,
 *   cổng chờ duyệt `waiting_approval` hoặc ngoài cửa sổ phản hồi miễn phí.
 * - Gắn cờ `needs_human_attention = true`, tạo TaskCenter và phát `ConversationEscalated`.
 * - Báo chính xác `isPausedForHuman()` để đồng hồ `Timeout` không nhắc chồng lên nhân viên.
 * =====================================================================
 */
class InboxWorkflowChannelResponder implements WorkflowChannelResponderContract
{
    public const CHANNEL_TYPE = 'inbox_conversation';

    public function __construct(
        protected readonly InboxDriverManager $drivers,
        protected readonly OmniInboxConfigService $config,
        protected readonly OutboundBubbleSplitter $bubbleSplitter,
        protected readonly ConversationWindowMemory $windowMemory,
    ) {}

    public function channelType(): string
    {
        return self::CHANNEL_TYPE;
    }

    /**
     * Gửi tin nhắn/ảnh đính kèm tới khách hàng, hoặc tự hạ về lưu nháp nếu kênh ở chế độ duyệt nháp / hết khung phản hồi.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function sendReply(int $correlationId, string $text, array $attachments = [], array $meta = []): array
    {
        $conversation = InboxConversation::query()->with(['channel', 'contact'])->find($correlationId);
        if ($conversation === null || $conversation->channel === null) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'conversation_not_found'];
        }

        /** @var InboxChannel $channel */
        $channel = $conversation->channel;
        $cleanText = trim($text);
        if ($cleanText === '' && $attachments === []) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'empty_reply'];
        }

        if (($guardResult = $this->guardBeforeDispatch($conversation, $meta)) !== null) {
            return $guardResult;
        }

        [$replyWindowOpen, $replyWindowReason] = $this->checkReplyWindow($channel, $conversation, $meta);

        // Chế độ duyệt nháp hoặc quá khung phản hồi miễn phí -> hạ an toàn về lưu nháp chờ nhân viên duyệt.
        if (
            $conversation->ai_mode !== ConversationAiMode::AiAuto->value
            || ! $replyWindowOpen
            || (bool) ($meta['force_draft'] ?? false)
        ) {
            return $this->saveDraftForApproval($correlationId, $cleanText, $attachments, array_merge($meta, [
                'reply_window_open'   => $replyWindowOpen,
                'reply_window_reason' => $replyWindowReason,
            ]));
        }

        $windowBundle = $this->windowMemory->resolve($conversation);
        $attachments = app(AiReplyPostProcessor::class)->filterDuplicatePriceListAttachments(
            $attachments,
            $conversation,
            $windowBundle,
        );

        $this->attachMediaAssets($conversation, $attachments);

        $writingSnapshot = $this->resolveWritingSnapshot($channel, $conversation, $meta);
        $splitPolicy = $this->bubbleSplitter->resolvePolicy($channel, $writingSnapshot);
        $bubbles = ($cleanText !== '' && $splitPolicy['enabled'])
            ? $this->bubbleSplitter->split(
                replyText: $cleanText,
                maxBubbles: $splitPolicy['max_bubbles'],
                minTotalChars: $splitPolicy['min_total_chars'],
                minBubbleChars: $splitPolicy['min_bubble_chars'],
            )
            : [$cleanText];

        if ($bubbles === []) {
            $bubbles = [''];
        }

        $firstMentionBundle = $this->bubbleSplitter->resolveGroupMention($channel, $conversation, $windowBundle, $bubbles[0]);
        $bubbles[0] = $firstMentionBundle['reply_text'];
        $firstBubbleMentions = $firstMentionBundle['mentions'];

        // Chốt kiểm tra cuối ngay trước khi ghi outbound DB (chặn race condition lúc chuẩn bị bong bóng).
        if (($finalGuard = $this->guardBeforeDispatch($conversation, $meta, refreshFromDb: true)) !== null) {
            return $finalGuard;
        }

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
                'platform_payload_json' => array_filter([
                    'mentions'        => $bubbleMentions !== [] ? $bubbleMentions : null,
                    'workflow_id'     => $meta['workflow_id'] ?? null,
                    'workflow_run_id' => $meta['run_id'] ?? null,
                ], static fn (mixed $v): bool => $v !== null) ?: null,
                'delivery_status'       => MessageDeliveryStatus::Pending->value,
                'ai_suggested_content'  => $bubbleText !== '' ? $bubbleText : null,
                'sent_at'               => $bubbleSentAt,
            ]);

            $outboundMessages[] = $outbound;
        }

        $lastOutbound = $outboundMessages[$lastIdx];
        $preview = ($lastOutbound->content !== null && trim((string) $lastOutbound->content) !== '')
            ? Str::limit((string) $lastOutbound->content, 280)
            : '[AI Workflow đã gửi hình ảnh]';

        $conversation->forceFill([
            'pending_ai_draft_text'      => null,
            'pending_ai_draft_meta_json' => null,
            'last_message_preview'       => $preview,
            'last_message_at'            => $lastOutbound->sent_at ?? $now,
        ])->save();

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
            'ok'          => true,
            'status'      => 'auto_sent',
            'message_id'  => $outboundMessages[0]->id,
            'message_ids' => array_map(static fn (InboxMessage $m): int => (int) $m->id, $outboundMessages),
        ];
    }

    /**
     * Lưu bản nháp câu trả lời từ Workflow vào `pending_ai_draft_text` để nhân viên / chủ shop duyệt.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public function saveDraftForApproval(int $correlationId, string $text, array $attachments = [], array $meta = []): array
    {
        $conversation = InboxConversation::query()->with('channel')->find($correlationId);
        if ($conversation === null) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'conversation_not_found'];
        }

        $cleanText = trim($text);
        if ($cleanText === '' && $attachments === []) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'empty_draft'];
        }

        if (($guardResult = $this->guardBeforeDispatch($conversation, $meta)) !== null) {
            return $guardResult;
        }

        $this->attachMediaAssets($conversation, $attachments);

        $replyWindowOpen = array_key_exists('reply_window_open', $meta)
            ? (bool) $meta['reply_window_open']
            : true;

        $draftMeta = [
            'generated_at'         => now()->toIso8601String(),
            'source'               => 'ai_workflow',
            'workflow_id'          => $meta['workflow_id'] ?? null,
            'workflow_run_id'      => $meta['run_id'] ?? null,
            'ai_execution_id'      => $meta['ai_execution_id'] ?? null,
            'is_timeout_followup'  => (bool) ($meta['is_timeout_followup'] ?? false),
            'attachments'          => $attachments,
            'outside_reply_window' => ! $replyWindowOpen,
            'reply_window_reason'  => $meta['reply_window_reason'] ?? null,
        ];

        $conversation->forceFill([
            'pending_ai_draft_text'      => $cleanText,
            'pending_ai_draft_meta_json' => $draftMeta,
        ])->save();

        ConversationUpdated::dispatch($conversation, null, 'ai_draft_saved');

        return [
            'ok'         => true,
            'status'     => 'draft_saved',
            'draft_text' => $cleanText,
            'draft_meta' => $draftMeta,
        ];
    }

    /**
     * Gắn cờ cần nhân viên xử lý gấp trên hội thoại, tạo TaskCenter (nếu bật) và phát event `ConversationEscalated`.
     *
     * @param  array<string, mixed>  $meta
     */
    public function escalate(int $correlationId, string $reason, array $meta = []): void
    {
        $conversation = InboxConversation::query()->with(['contact', 'channel'])->find($correlationId);
        if ($conversation === null) {
            return;
        }

        $cleanReason = trim($reason) !== '' ? trim($reason) : 'Quy trình AI Workflow chuyển nhân viên hỗ trợ.';
        $priority = in_array($meta['priority'] ?? 'high', ['normal', 'high', 'urgent'], true)
            ? (string) ($meta['priority'] ?? 'high')
            : 'high';

        $conversation->forceFill([
            'needs_human_attention' => true,
            'escalation_reason'     => Str::limit($cleanReason, 250, ''),
        ])->save();

        if ($this->config->escalateNotifyEnabled() && app()->bound(TaskTrackerContract::class)) {
            try {
                /** @var TaskTrackerContract $tracker */
                $tracker = app(TaskTrackerContract::class);
                $customerName = $conversation->contact?->display_name ?? ('Hội thoại #' . $conversation->id);

                $task = $tracker->create(new CreateTaskRunDto(
                    dedupeKey: "omniinbox:wf_escalate:{$conversation->id}:" . now()->format('YmdHi'),
                    module: InboxEscalationTaskCenterAdapter::MODULE,
                    taskType: InboxEscalationTaskCenterAdapter::TASK_TYPE,
                    title: (new InboxEscalationTaskCenterAdapter())->formatTitle([
                        'customer_name' => $customerName,
                        'reason'        => $cleanReason,
                    ]),
                    channelGroupId: $conversation->channel?->channel_group_id
                        ? (string) $conversation->channel->channel_group_id
                        : null,
                    taskableType: InboxConversation::class,
                    taskableId: (string) $conversation->id,
                    initiatedBy: null,
                    meta: array_merge([
                        'priority' => $priority,
                        'reason'   => $cleanReason,
                        'platform' => $conversation->channel?->platform,
                        'source'   => 'ai_workflow',
                    ], $meta),
                ));
                $tracker->complete($task->id, ['escalated' => true, 'source' => 'ai_workflow']);
            } catch (Throwable) {
                // Không chặn luồng nghiệp vụ nếu TaskCenter chưa sẵn sàng.
            }
        }

        ConversationEscalated::dispatch($conversation, $cleanReason, $priority);
    }

    /**
     * Kiểm tra hội thoại có đang bị nhân viên tiếp quản / tạm dừng hay không (dùng cho Scheduler Timeout).
     */
    public function isPausedForHuman(int $correlationId): bool
    {
        $conversation = InboxConversation::query()->find($correlationId);
        if ($conversation === null || $conversation->isTrainingRoom() || $conversation->isExecutiveRoom()) {
            return true;
        }

        return $conversation->ai_mode === ConversationAiMode::HumanTakeover->value
            || (bool) $conversation->needs_human_attention
            || ($conversation->ai_paused_until !== null && $conversation->ai_paused_until->isFuture());
    }

    /**
     * CHỨC NĂNG: Chốt an toàn ngay trước khi gửi tin/lưu nháp từ Workflow — chặn tin cũ bị vượt mặt
     * bởi tin mới (`debounce_token`) hoặc nhân viên vừa nhảy vào tiếp quản (`human_takeover` / `ai_paused_until`).
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>|null
     */
    protected function guardBeforeDispatch(
        InboxConversation $conversation,
        array $meta,
        bool $refreshFromDb = false,
    ): ?array {
        $shouldDoubleCheck = array_key_exists('double_check_after_llm', $meta)
            ? (bool) $meta['double_check_after_llm']
            : $this->config->doubleCheckAfterLlm();

        $fresh = $refreshFromDb ? $conversation->fresh() : $conversation;
        if ($fresh === null) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'conversation_not_found'];
        }

        $expectedToken = isset($meta['expected_debounce_token']) ? trim((string) $meta['expected_debounce_token']) : '';
        if ($shouldDoubleCheck && $expectedToken !== '' && (string) ($fresh->debounce_token ?? '') !== $expectedToken) {
            return ['ok' => false, 'status' => 'skipped', 'reason' => 'debounce_superseded_after_llm'];
        }

        $isManualDraft = (bool) ($meta['initiated_manual_draft'] ?? false);
        if (! $isManualDraft) {
            if (
                $fresh->ai_mode === ConversationAiMode::HumanTakeover->value
                || ($fresh->ai_paused_until !== null && $fresh->ai_paused_until->isFuture())
            ) {
                return ['ok' => false, 'status' => 'skipped', 'reason' => 'human_intervened_after_llm'];
            }

            if ((bool) ($meta['is_timeout_followup'] ?? false) && (bool) $fresh->needs_human_attention) {
                return ['ok' => false, 'status' => 'skipped', 'reason' => 'human_intervened_after_llm'];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array{0: bool, 1: ?string}
     */
    protected function checkReplyWindow(InboxChannel $channel, InboxConversation $conversation, array $meta): array
    {
        if (array_key_exists('reply_window_open', $meta)) {
            return [(bool) $meta['reply_window_open'], isset($meta['reply_window_reason']) ? (string) $meta['reply_window_reason'] : null];
        }

        if ($this->drivers->supports((string) $channel->platform)) {
            $window = $this->drivers->forChannel($channel)->checkReplyWindow($channel, $conversation);

            return [$window->canSendFreeReply, $window->reason];
        }

        return [true, null];
    }

    /**
     * @param  list<array<string, mixed>>  $attachments
     */
    protected function attachMediaAssets(InboxConversation $conversation, array $attachments): void
    {
        if ($attachments === []) {
            return;
        }

        $mediaService = app(ConversationMediaService::class);
        foreach ($attachments as $att) {
            if (! empty($att['media_asset_id'])) {
                try {
                    $mediaService->attachAsset($conversation, (int) $att['media_asset_id'], 'ai_design');
                } catch (Throwable) {
                    // Bỏ qua lỗi gắn liên kết phụ.
                }
            }
        }
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    protected function resolveWritingSnapshot(
        InboxChannel $channel,
        InboxConversation $conversation,
        array $meta,
    ): ?\Modules\WritingStyle\DTOs\WritingProfileSnapshotDto {
        $profileId = isset($meta['writing_profile_id']) && is_numeric($meta['writing_profile_id'])
            ? (int) $meta['writing_profile_id']
            : $this->config->defaultWritingProfileId($channel, $conversation);

        if (! $profileId || ! class_exists(WritingProfile::class)) {
            return null;
        }

        try {
            $profile = WritingProfile::query()->find($profileId);
            if ($profile === null) {
                return null;
            }

            return app(WritingProfileSnapshotService::class)->snapshot($profile);
        } catch (Throwable) {
            return null;
        }
    }
}
