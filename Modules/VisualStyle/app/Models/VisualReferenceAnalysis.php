<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_reference_analyses` — Kết quả phân tích
 * 8 DNA, DNA riêng theo ngăn chất liệu (`ingredient_category`,
 * `ingredient_dna_json`), trạng thái áp dụng từng nhóm, ngoại lệ nội dung
 * mẫu & số đo Python theo từng `reference_revision`.
 * =====================================================================
 */
class VisualReferenceAnalysis extends Model
{
    protected $table = 'visual_reference_analyses';

    protected $fillable = [
        'visual_reference_id',
        'reference_revision',
        'schema_version',
        'ingredient_category',
        'ingredient_dna_json',
        'raw_dna_json',
        'section_states_json',
        'normalized_traits_json',
        'content_exclusions_json',
        'metrics_json',
        'confidence',
        'model_name',
        'provider_key',
        'prompt_version',
        'ai_run_id',
        'is_stale',
        'diagnostics_json',
    ];

    protected $attributes = [
        'reference_revision' => 1,
        'schema_version'     => '2.0',
        'is_stale'           => false,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'visual_reference_id'     => 'integer',
            'reference_revision'      => 'integer',
            'ingredient_dna_json'     => 'array',
            'raw_dna_json'            => 'array',
            'section_states_json'     => 'array',
            'normalized_traits_json'  => 'array',
            'content_exclusions_json' => 'array',
            'metrics_json'            => 'array',
            'confidence'              => 'float',
            'ai_run_id'               => 'string',
            'is_stale'                => 'boolean',
            'diagnostics_json'        => 'array',
        ];
    }

    /** CHỨC NĂNG: Ảnh tham chiếu liên quan. */
    public function reference(): BelongsTo
    {
        return $this->belongsTo(VisualReference::class, 'visual_reference_id');
    }
}
