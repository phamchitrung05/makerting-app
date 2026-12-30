<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_pinterest_connections` — lưu kết nối
 * OAuth2 Pinterest API v5 của tài khoản cá nhân chủ xưởng.
 * =====================================================================
 *
 * Bảo mật: `access_token_encrypted` & `refresh_token_encrypted` sử dụng
 * cast `encrypted` của Laravel và ẩn hoàn toàn trong `$hidden` để không
 * bao giờ rò rỉ ra JSON/API response.
 */
class VisualPinterestConnection extends Model
{
    public const STATUS_ACTIVE  = 'active';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_REVOKED = 'revoked';

    protected $table = 'visual_pinterest_connections';

    protected $fillable = [
        'pinterest_user_id',
        'username',
        'account_name',
        'avatar_url',
        'access_token_encrypted',
        'refresh_token_encrypted',
        'token_expires_at',
        'refresh_token_expires_at',
        'scopes_json',
        'status',
        'connected_by',
        'last_synced_at',
    ];

    protected $hidden = [
        'access_token_encrypted',
        'refresh_token_encrypted',
    ];

    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'access_token_encrypted'   => 'encrypted',
            'refresh_token_encrypted'  => 'encrypted',
            'token_expires_at'         => 'datetime',
            'refresh_token_expires_at' => 'datetime',
            'scopes_json'              => 'array',
            'connected_by'             => 'integer',
            'last_synced_at'           => 'datetime',
        ];
    }

    /** CHỨC NĂNG: Các Board thuộc tài khoản này. */
    public function boards(): HasMany
    {
        return $this->hasMany(VisualPinterestBoard::class, 'connection_id')->orderBy('name');
    }

    /** CHỨC NĂNG: Cho biết token sắp hết hạn trong khoảng đệm hay chưa. */
    public function isTokenExpiringSoon(int $bufferSeconds = 300): bool
    {
        if ($this->token_expires_at === null) {
            return false;
        }

        return $this->token_expires_at->copy()->subSeconds($bufferSeconds)->isPast();
    }
}
