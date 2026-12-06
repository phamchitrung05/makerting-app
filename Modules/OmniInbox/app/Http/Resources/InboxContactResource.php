<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class InboxContactResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                => $this->id,
            'inbox_channel_id'  => $this->inbox_channel_id,
            'platform'          => $this->platform,
            'external_user_id'  => $this->external_user_id,
            'display_name'      => $this->display_name,
            'avatar_url'        => $this->avatar_url,
            'phone'             => $this->phone,
            'email'             => $this->email,
            'address'           => $this->address,
            'notes'             => $this->notes,
            'last_seen_at'      => $this->last_seen_at?->toIso8601String(),
        ];
    }
}
