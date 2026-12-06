<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InboxMessageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                  => $this->id,
            'conversation_id'     => $this->conversation_id,
            'direction'           => $this->direction,
            'sender_type'         => $this->sender_type,
            'sender_user_id'      => $this->sender_user_id,
            'sender_name'         => $this->whenLoaded('senderUser', fn () => $this->senderUser?->name),
            'external_message_id' => $this->external_message_id,
            'message_type'         => $this->message_type,
            'content'              => $this->content,
            'attachments_json'     => $this->attachments_json ?? [],
            'delivery_status'      => $this->delivery_status,
            'error_code'           => $this->error_code,
            'error_message'        => $this->error_message,
            'ai_run_id'            => $this->ai_run_id,
            'ai_suggested_content' => $this->ai_suggested_content,
            'was_ai_edited'        => (bool) $this->was_ai_edited,
            'sent_at'              => ($this->sent_at ?? $this->created_at)?->toIso8601String(),
            'created_at'          => $this->created_at?->toIso8601String(),
        ];
    }
}
