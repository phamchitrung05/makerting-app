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
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): định nghĩa kiểu cast JSON & timestamp.
 * - oauthApp() / channelGroup() / contacts() / conversations(): các quan hệ Eloquent.
 * - scopeActive() / scopeForPlatform(): query scopes lọc kênh hoạt động và theo nền tảng.
 * - setting(string $key, mixed $default): đọc cấu hình con trong `settings_json`.
 * - humanPauseMinutes() / debounceSeconds(): lấy cấu hình kế thừa 3 tầng từ `OmniInboxConfigService`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính Eloquent bảng `inbox_channels`.
 * - OUTPUT: Quan hệ, scopes và helper cấu hình kênh an toàn (ẩn `credentials_encrypted`).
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

    /**
     * CHỨC NĂNG: Khai báo cast kiểu mảng cho `settings_json` và datetime cho các mốc token/webhook.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'settings_json'            => 'array',
            'token_expires_at'         => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'last_webhook_at'          => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới OAuth Client App dùng chung trong `Modules/Core` (nếu kênh dùng OAuth).
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function oauthApp(): BelongsTo
    {
        return $this->belongsTo(OAuthClientApp::class, 'oauth_client_app_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới nhóm kênh/ngách thương hiệu `ChannelGroup` trong `Modules/Identity`.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function channelGroup(): BelongsTo
    {
        return $this->belongsTo(ChannelGroup::class, 'channel_group_id');
    }

    /**
     * CHỨC NĂNG: Danh sách khách hàng (`InboxContact`) đã nhắn tin qua kênh này.
     * INPUT: không. OUTPUT: HasMany.
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(InboxContact::class, 'inbox_channel_id');
    }

    /**
     * CHỨC NĂNG: Danh sách cuộc hội thoại (`InboxConversation`) thuộc kênh này.
     * INPUT: không. OUTPUT: HasMany.
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(InboxConversation::class, 'inbox_channel_id');
    }

    /**
     * CHỨC NĂNG: Scope lọc các kênh đang ở trạng thái `active`.
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', 'active');
    }

    /**
     * CHỨC NĂNG: Scope lọc kênh theo mã nền tảng (`facebook_messenger`, `zalo_oa`, `web_widget`).
     * INPUT: Builder $query, string $platform. OUTPUT: Builder.
     */
    public function scopeForPlatform(Builder $query, string $platform): Builder
    {
        return $query->where('platform', $platform);
    }

    /**
     * CHỨC NĂNG: Đọc giá trị cấu hình con trong cột `settings_json` bằng dot-notation.
     * INPUT: string $key, mixed $default. OUTPUT: mixed.
     */
    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings_json ?? [], $key, $default);
    }

    /**
     * CHỨC NĂNG: Lấy số phút tạm dừng AI khi nhân viên vừa trả lời thủ công (kế thừa từ `OmniInboxConfigService`).
     * INPUT: không. OUTPUT: int.
     */
    public function humanPauseMinutes(): int
    {
        return app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->humanPauseMinutes($this);
    }

    /**
     * CHỨC NĂNG: Lấy số giây debounce gom tin nhắn liên tiếp theo kênh/cấu hình chung.
     * INPUT: không. OUTPUT: int.
     */
    public function debounceSeconds(): int
    {
        return app(\Modules\OmniInbox\Services\OmniInboxConfigService::class)->debounceSeconds($this);
    }
}
