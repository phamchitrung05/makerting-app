<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Services\ChannelTokenService;

class InboxChannelResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $platformEnum = InboxPlatform::tryFrom((string) $this->platform);
        $tokens = app(ChannelTokenService::class);
        $masked = $tokens->maskedCredentials($this->resource);

        return [
            'id'                         => $this->id,
            'code'                       => $this->code,
            'platform'                   => $this->platform,
            'platform_label'             => $platformEnum?->label() ?? $this->platform,
            'platform_icon'              => $platformEnum?->icon() ?? 'tabler-message',
            'platform_color'             => $platformEnum?->color() ?? 'primary',
            'auth_type'                  => $this->auth_type,
            'oauth_client_app_id'        => $this->oauth_client_app_id,
            'channel_group_id'           => $this->channel_group_id,
            'external_channel_id'        => $this->external_channel_id,
            'name'                       => $this->name,
            'avatar_url'                 => $this->avatar_url,
            'default_ai_mode'            => $this->default_ai_mode,
            'default_writing_profile_id' => $this->default_writing_profile_id,
            'default_visual_style_id'    => $this->default_visual_style_id,
            'settings_json'              => $this->settings_json ?? [],
            'status'                     => $this->status,
            'webhook_url'                => url("/api/v1/webhooks/omni-inbox/{$this->platform}/{$this->code}"),
            'credentials_masked'         => $masked,
            'has_credentials'            => $masked !== [],
            'token_expires_at'           => $this->token_expires_at?->toIso8601String(),
            'last_webhook_at'            => $this->last_webhook_at?->toIso8601String(),
            'conversations_count'        => $this->whenCounted('conversations'),
            'created_at'                 => $this->created_at?->toIso8601String(),
            'updated_at'                 => $this->updated_at?->toIso8601String(),
        ];
    }
}
