<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Services\ConversationGroupingService;
use Modules\OmniInbox\Services\ConversationNoteService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Modules\OmniInbox\Services\ConversationWorkChecklistService;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource tuần tự hóa thông tin cuộc hội thoại đa kênh
 * (`InboxConversation`) phục vụ màn hình Live Chat.
 * =====================================================================
 *
 * Hợp nhất trạng thái `reply_window` (24h/48h) từ driver, cấu hình kế thừa
 * 3 tầng (`effective_writing_profile_id`, `effective_visual_style_id`), bản nháp
 * AI và các quan hệ `channel`, `contact`, `tags`, `messages` khi đã eager load.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): xuất mảng dữ liệu đầy đủ của hội thoại.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `InboxConversation` và `Request`.
 * - OUTPUT: array<string, mixed> chi tiết hội thoại dùng cho danh sách và khung chat.
 * =====================================================================
 */
class InboxConversationResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Tuần tự hóa `InboxConversation` kèm `reply_window` và quan hệ đã tải.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $channel = $this->relationLoaded('channel') ? $this->channel : null;
        $replyWindow = null;
        if ($channel !== null) {
            $drivers = app(InboxDriverManager::class);
            if ($drivers->supports((string) $channel->platform)) {
                $replyWindow = $drivers->forChannel($channel)
                    ->checkReplyWindow($channel, $this->resource)
                    ->toArray();
            }
        }

        $config = app(OmniInboxConfigService::class);
        $linkedThreads = is_array($this->linked_threads)
            ? $this->linked_threads
            : [app(ConversationGroupingService::class)->formatThreadSummary($this->resource)];
        $phoneNormalized = $this->relationLoaded('contact') ? trim((string) ($this->contact?->phone_normalized ?? '')) : '';
        $mergedGroupKey = $this->merged_group_key
            ?? ($phoneNormalized !== '' ? 'phone:' . $phoneNormalized : 'conv:' . $this->id);

        $rawUnseenSinceCheckpoint = $this->resource->getAttribute('unseen_since_checkpoint_count');
        $unseenSinceCheckpoint = $rawUnseenSinceCheckpoint !== null
            ? (int) $rawUnseenSinceCheckpoint
            : ($this->relationLoaded('messages')
                ? app(ConversationSeenWatermarkService::class)->countUnseenSinceCheckpoint($this->resource)
                : 0);

        $workflowProgress = null;
        if (
            ! (bool) ($this->is_training ?? false)
            && ! $this->resource->isExecutiveRoom()
            && app()->bound(WorkflowDispatcherContract::class)
        ) {
            try {
                $workflowProgress = app(WorkflowDispatcherContract::class)
                    ->findActiveRunSummary('inbox_conversation', (int) $this->id);
            } catch (Throwable) {
                $workflowProgress = null;
            }
        }

        return [
            'id'                           => $this->id,
            'inbox_channel_id'             => $this->inbox_channel_id,
            'inbox_contact_id'             => $this->inbox_contact_id,
            'thread_type'                  => (string) ($this->thread_type ?: 'user'),
            'is_training'                  => (bool) ($this->is_training ?? false),
            'is_executive_room'            => $this->resource->isExecutiveRoom(),
            'executive_require_mention'    => (bool) data_get($this->context_json, 'executive_require_mention', false),
            'auto_approve_owner_training'  => (bool) data_get($this->context_json, 'auto_approve_owner_training', true),
            'status'                       => $this->status,
            'ai_mode'                      => $this->ai_mode,
            'ai_paused_until'              => $this->ai_paused_until?->toIso8601String(),
            'is_ai_paused'                 => $this->ai_paused_until !== null && $this->ai_paused_until->isFuture(),
            'writing_profile_id'           => $this->writing_profile_id,
            'visual_style_id'              => $this->visual_style_id,
            'effective_writing_profile_id' => $config->defaultWritingProfileId($channel, $this->resource),
            'effective_visual_style_id'    => $config->defaultVisualStyleId($channel, $this->resource),
            'assigned_user_id'             => $this->assigned_user_id,
            'unread_count'                 => (int) $this->unread_count,
            'needs_human_attention'        => (bool) $this->needs_human_attention,
            'escalation_reason'            => $this->escalation_reason,
            'last_message_preview'         => $this->last_message_preview,
            'last_message_at'              => $this->last_message_at?->toIso8601String(),
            'last_customer_message_at'     => $this->last_customer_message_at?->toIso8601String(),
            'staff_last_seen_message_id'   => $this->staff_last_seen_message_id !== null ? (int) $this->staff_last_seen_message_id : null,
            'staff_last_seen_at'           => $this->staff_last_seen_at?->toIso8601String(),
            'unseen_since_checkpoint_count' => $unseenSinceCheckpoint,
            'ai_insights_json'             => $this->ai_insights_json,
            'rolling_summary'              => $this->rolling_summary_json,
            'work_checklist'               => app(ConversationWorkChecklistService::class)->normalize($this->resource),
            'internal_notes'               => app(ConversationNoteService::class)->normalize($this->resource),
            'pending_ai_draft_text'        => $this->pending_ai_draft_text,
            'pending_ai_draft_meta_json'   => $this->pending_ai_draft_meta_json,
            'workflow_progress'            => $workflowProgress,
            'context_json'             => $this->context_json ?? [],
            'outcome'                      => $this->outcome,
            'reply_window'                 => $replyWindow,
            'merged_group_key'             => $mergedGroupKey,
            'merged_unread_count'          => (int) ($this->merged_unread_count ?? $this->unread_count),
            'merged_needs_human_attention' => (bool) ($this->merged_needs_human_attention ?? $this->needs_human_attention),
            'linked_threads'               => $linkedThreads,
            'channel'                  => $this->whenLoaded('channel', fn () => (new InboxChannelResource($this->channel))->resolve($request)),
            'contact'                  => $this->whenLoaded('contact', fn () => (new InboxContactResource($this->contact))->resolve($request)),
            'tags'                     => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($t) => [
                'id'   => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
            ])->values()),
            'messages'                 => $this->whenLoaded('messages', fn () => InboxMessageResource::collection($this->messages)->resolve($request)),
            'has_more_messages'        => $this->whenLoaded('messages', fn () => (bool) ($this->resource->getAttribute('has_more_messages') ?? false)),
            'messages_page_size'       => $this->whenLoaded('messages', fn () => (int) ($this->resource->getAttribute('messages_page_size') ?? $config->chatMessagesPageSize())),
            'created_at'               => $this->created_at?->toIso8601String(),
            'updated_at'               => $this->updated_at?->toIso8601String(),
        ];
    }
}
