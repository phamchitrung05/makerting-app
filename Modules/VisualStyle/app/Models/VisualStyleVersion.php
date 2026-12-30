<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\VisualStyle\Enums\VisualStyleVersionStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_style_versions` — Lưu bản chụp bất biến
 * theo từng phiên bản của Visual Style phục vụ so diff, duyệt & rollback.
 * =====================================================================
 */
class VisualStyleVersion extends Model
{
    protected $table = 'visual_style_versions';

    protected $fillable = [
        'visual_style_id',
        'version_number',
        'schema_version',
        'design_type',
        'dna_json',
        'subject_rules_json',
        'field_locks_json',
        'source_reference_ids_json',
        'negative_prompt',
        'status',
        'change_note',
        'published_by',
        'published_at',
        'created_by',
    ];

    protected $attributes = [
        'schema_version' => '1.0',
        'design_type'    => 'product_photo',
        'status'         => 'published',
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'visual_style_id'           => 'integer',
            'version_number'            => 'integer',
            'dna_json'                  => 'array',
            'subject_rules_json'        => 'array',
            'field_locks_json'          => 'array',
            'source_reference_ids_json' => 'array',
            'published_by'              => 'integer',
            'published_at'              => 'datetime',
            'created_by'                => 'integer',
        ];
    }

    /** CHỨC NĂNG: Style liên quan. */
    public function style(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'visual_style_id');
    }

    /** CHỨC NĂNG: Chỉ lấy phiên bản đã phát hành. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', VisualStyleVersionStatus::Published->value);
    }
}
