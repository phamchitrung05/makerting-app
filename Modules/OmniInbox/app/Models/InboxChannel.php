<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Models\OAuthClientApp;
use Modules\Identity\Models\ChannelGroup;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model kênh kết nối OmniInbox (`inbox_channels`).
 * =====================================================================
 *
 * Đại diện 1 Facebook Fanpage, 1 Zalo OA hoặc 1 Website Chat Widget.
 * Chuỗi bí mật (`page_access_token`, `app_secret`, `verify_token`,
 * `refresh_token`, `oa_secret_key`) được mã hóa qua `CredentialVault` trong
 * cột `credentials_encrypted`.
 * =====================================================================
 */
class InboxChannel extends Model
{
    use SoftDeletes;

    protected $table = 'inbox_channels';

    protected $fillable = [
        'code',
        'platform',
        'auth_type',
        'oauth_client_app_id',
        'channel_group_id',
        'external_channel_id',
        'name',
        'avatar_url',
        'credentials_encrypted',
        'token_expires_at',
        'refresh_token_expires_at',
        'default_ai_mode',
        'default_writing_profile_id',
        'default_visual_style_id',
        'settings_json',
        'status',
        'last_webhook_at',
        'created_by',
        'updated_by',
    ];

    protected $hidden = [
        'credentials_encrypted',
    ];

    protected function casts(): array
    {
        return [
            'settings_json'            => 'array',
            'token_expires_at'         => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'last_webhook_at'          => 'datetime',
        ];
    }

    public function oauthApp(): BelongsTo
    {
        return $this->belongsTo(OAuthClientApp::class, 'oauth_client_app_id');
    }

    public function channelGroup(): BelongsTo
    {
        return $this->belongsTo(ChannelGroup::class, 'channel_group_id');
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(InboxContact::class, 'inbox_channel_id');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(InboxConversation::class, 'inbox_channel_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    public function scopeForPlatform(Builder $query, string $platform): Builder
    {
        return $query->where('platform', $platform);
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings_json ?? [], $key, $default);
    }

    public function humanPauseMinutes(): int
    {
        return app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->humanPauseMinutes($this);
    }

    public function debounceSeconds(): int
    {
        return app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->debounceSeconds($this);
    }
}
