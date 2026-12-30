<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_style_references` — Bảng nối 1 VisualStyle
 * với nhiều VisualReference kèm vai trò học (`overall`, `typography_only`,
 * `color_only`, `layout_only`, `illustration_only`, `negative_example`).
 * =====================================================================
 */
class VisualStyleReference extends Model
{
    public const REVIEW_PENDING  = 'pending';
    public const REVIEW_APPROVED = 'approved';
    public const REVIEW_REJECTED = 'rejected';

    protected $table = 'visual_style_references';

    protected $fillable = [
        'visual_style_id',
        'visual_reference_id',
        'role',
        'allowed_traits_json',
        'is_negative_example',
        'review_state',
        'sort_order',
        'note',
        'added_by',
    ];

    protected $attributes = [
        'role'                => 'overall',
        'is_negative_example' => false,
        'review_state'        => self::REVIEW_APPROVED,
        'sort_order'          => 0,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'visual_style_id'     => 'integer',
            'visual_reference_id' => 'integer',
            'allowed_traits_json' => 'array',
            'is_negative_example' => 'boolean',
            'sort_order'          => 'integer',
            'added_by'            => 'integer',
        ];
    }

    /** CHỨC NĂNG: Style liên quan. */
    public function style(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'visual_style_id');
    }

    /** CHỨC NĂNG: Ảnh tham chiếu liên quan. */
    public function reference(): BelongsTo
    {
        return $this->belongsTo(VisualReference::class, 'visual_reference_id');
    }
}
