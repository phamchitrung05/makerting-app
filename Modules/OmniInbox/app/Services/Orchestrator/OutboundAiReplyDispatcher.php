<?php

namespace Modules\OmniInbox\Services\Orchestrator;

use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\WritingStyle\DTOs\WritingProfileSnapshotDto;
use Modules\WritingStyle\Models\WritingProfile;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối gửi tự động (1 hoặc nhiều bong bóng nối tiếp)
 * hoặc lưu nháp chờ duyệt sau khi AI Agent hoàn tất suy luận
 * (`OutboundAiReplyDispatcher`).
 * =====================================================================
 */
class OutboundAiReplyDispatcher
{
    public function __construct(
        protected readonly OutboundBubbleSplitter $bubbleSplitter,
    ) {}

    /**
     * CHỨC NĂNG: Tách bong bóng, gắn `@mention` đầu tiên, lưu `InboxMessage` và đẩy `SendOutboundMessageJob`.
     *
     * @param  array<string, mixed>  $windowBundle
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<int, int>  $replyQuotesByBubble
     * @param  array<string, mixed>  $insightsUpdates
     * @return array<string, mixed>
     */
    public function dispatchAutoReply(
        InboxChannel $channel,
        InboxConversation $conversation,
        AgentRunResultDto $result,
        string $replyText,
        ?WritingProfileSnapshotDto $writingSnapshot,
        array $windowBundle,
        array $attachments,
        array $replyQuotesByBubble,
        array $insightsUpdates,
    ): array {
        $splitPolicy = $this->bubbleSplitter->resolvePolicy($channel, $writingSnapshot);
        $bubbles = ($replyText !== '' && $splitPolicy['enabled'])
            ? $this->bubbleSplitter->split(
                replyText: $replyText,
                maxBubbles: $splitPolicy['max_bubbles'],
                minTotalChars: $splitPolicy['min_total_chars'],
                minBubbleChars: $splitPolicy['min_bubble_chars'],
            )
            : [$replyText];

        if ($bubbles === []) {
            $bubbles = [''];
        }

        $firstMentionBundle = $this->bubbleSplitter->resolveGroupMention($channel, $conversation, $windowBundle, $bubbles[0]);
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

    /**
     * CHỨC NĂNG: Lưu nháp phản hồi AI chờ nhân viên duyệt trên Live Chat.
     *
     * @param  list<array<string, mixed>>  $attachments
     * @param  array<int, int>  $replyQuotesByBubble
     * @param  array<string, mixed>  $insightsUpdates
     * @return array<string, mixed>
     */
    public function saveDraft(
        InboxConversation $conversation,
        AgentRunResultDto $result,
        string $replyText,
        ?WritingProfile $writingProfile,
        ?VisualStyle $visualStyle,
        array $attachments,
        array $replyQuotesByBubble,
        bool $replyWindowOpen,
        ?string $replyWindowReason,
        array $insightsUpdates,
    ): array {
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

        return [
            'status'       => 'draft_saved',
            'draft_text'   => $replyText,
            'draft_meta'   => $draftMeta,
            'execution_id' => $result->executionId,
            'ai_run_id'    => $result->aiRunId,
            'insights'     => $insightsUpdates['ai_insights_json'] ?? $conversation->ai_insights_json,
        ];
    }
}
