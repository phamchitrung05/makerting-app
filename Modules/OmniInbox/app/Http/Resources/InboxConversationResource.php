<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Services\OmniInboxConfigService;

class InboxConversationResource extends JsonResource
{
    /** @return array<string, mixed> */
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

        return [
            'id'                           => $this->id,
            'inbox_channel_id'             => $this->inbox_channel_id,
            'inbox_contact_id'             => $this->inbox_contact_id,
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
            'pending_ai_draft_text'        => $this->pending_ai_draft_text,
            'pending_ai_draft_meta_json'   => $this->pending_ai_draft_meta_json,
            'context_json'             => $this->context_json ?? [],
            'outcome'                  => $this->outcome,
            'reply_window'             => $replyWindow,
            'channel'                  => $this->whenLoaded('channel', fn () => (new InboxChannelResource($this->channel))->resolve($request)),
            'contact'                  => $this->whenLoaded('contact', fn () => (new InboxContactResource($this->contact))->resolve($request)),
            'tags'                     => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($t) => [
                'id'   => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
            ])->values()),
            'messages'                 => $this->whenLoaded('messages', fn () => InboxMessageResource::collection($this->messages)->resolve($request)),
            'created_at'               => $this->created_at?->toIso8601String(),
            'updated_at'               => $this->updated_at?->toIso8601String(),
        ];
    }
}
