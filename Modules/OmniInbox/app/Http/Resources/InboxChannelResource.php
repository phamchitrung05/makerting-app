<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Services\ChannelTokenService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource tuần tự hóa thông tin kênh kết nối OmniInbox.
 * =====================================================================
 *
 * Tự động gắn metadata nền tảng (`platform_label`, `platform_icon`, `platform_color`),
 * tính Webhook URL công khai và che giấu toàn bộ bí mật qua `ChannelTokenService::maskedCredentials()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): xuất mảng dữ liệu kênh an toàn cho Frontend Admin.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `InboxChannel` và `Request`.
 * - OUTPUT: array<string, mixed> (không bao giờ trả về chuỗi secret giải mã).
 * =====================================================================
 */
class InboxChannelResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Tuần tự hóa model `InboxChannel` thành JSON response an toàn cho UI.
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed> gồm metadata nền tảng, `webhook_url`, `credentials_masked`.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $platformEnum = InboxPlatform::tryFrom((string) $this->platform);
        $tokens = app(ChannelTokenService::class);
        $drivers = app(InboxDriverManager::class);
        $masked = $tokens->maskedCredentials($this->resource);
        $appId = $tokens->getCredential($this->resource, 'app_id');
        $driver = $drivers->supports((string) $this->platform)
            ? $drivers->forChannel($this->resource)
            : null;
        $oauthCapable = $driver instanceof OAuthCapableDriverContract;
        $qrCapable = $driver instanceof QrSessionCapableDriverContract;
        $hasRefreshToken = $tokens->getCredential($this->resource, 'refresh_token') !== null;
        $hasQrSession = $qrCapable
            && ! empty($masked['imei'])
            && ! empty($masked['own_uid']);

        $personaName = trim((string) data_get($this->settings_json, 'ai_persona_name', ''));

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
            'app_id'                     => $appId,
            'name'                       => $this->name,
            'ai_persona_name'            => $personaName !== '' ? $personaName : null,
            'avatar_url'                 => $this->avatar_url,
            'default_ai_mode'            => $this->default_ai_mode,
            'default_writing_profile_id' => $this->default_writing_profile_id,
            'default_visual_style_id'    => $this->default_visual_style_id,
            'settings_json'              => $this->settings_json ?? [],
            'status'                     => $this->status,
            'webhook_url'                => url("/api/v1/webhooks/omni-inbox/{$this->platform}/{$this->code}"),
            'oauth_callback_url'         => $oauthCapable ? url("/api/v1/admin/omni-inbox/channels/oauth/{$this->platform}/callback") : null,
            'oauth_capable'              => $oauthCapable,
            'oauth_ready'                => $oauthCapable && ($appId !== null || $this->oauthApp !== null),
            'qr_capable'                 => $qrCapable,
            'qr_ready'                   => $hasQrSession && $this->status === ChannelStatus::Active->value,
            'has_qr_session'             => $hasQrSession,
            'has_refresh_token'          => $hasRefreshToken,
            'credentials_masked'         => $masked,
            'has_credentials'            => $masked !== [],
            'token_expires_at'           => $this->token_expires_at?->toIso8601String(),
            'refresh_token_expires_at'   => $this->refresh_token_expires_at?->toIso8601String(),
            'is_token_expiring_soon'     => $this->token_expires_at !== null && $this->token_expires_at->lte(now()->addHours(4)),
            'last_webhook_at'            => $this->last_webhook_at?->toIso8601String(),
            'conversations_count'        => $this->whenCounted('conversations'),
            'created_at'                 => $this->created_at?->toIso8601String(),
            'updated_at'                 => $this->updated_at?->toIso8601String(),
        ];
    }
}
