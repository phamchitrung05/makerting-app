<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_pinterest_boards` — lưu danh sách Board
 * Pinterest cá nhân (cả PUBLIC, PROTECTED và SECRET) cùng cấu hình ánh xạ
 * tự động vào 5 ngăn của Kho Chất liệu Thiết kế.
 * =====================================================================
 */
class VisualPinterestBoard extends Model
{
    protected $table = 'visual_pinterest_boards';

    protected $fillable = [
        'connection_id',
        'external_board_id',
        'name',
        'description',
        'privacy',
        'pin_count',
        'cover_image_url',
        'mapped_category',
        'default_role',
        'auto_sync',
        'last_sync_cursor',
        'last_synced_at',
    ];

    protected $attributes = [
        'privacy'         => 'PUBLIC',
        'pin_count'       => 0,
        'mapped_category' => 'decoration_motif',
        'default_role'    => 'decoration_only',
        'auto_sync'       => false,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'connection_id'  => 'integer',
            'pin_count'      => 'integer',
            'auto_sync'      => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    /** CHỨC NĂNG: Tài khoản Pinterest sở hữu Board. */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(VisualPinterestConnection::class, 'connection_id');
    }

    /** CHỨC NĂNG: Các chất liệu đã lưu từ Board. */
    public function references(): HasMany
    {
        return $this->hasMany(VisualReference::class, 'pinterest_board_id');
    }
}
