<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\VisualStyle\Enums\VisualStyleVariantProposalStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_style_variant_proposals` — Phiếu đề xuất
 * tách Biến thể Visual Style mới từ bằng chứng phản hồi tích lũy (Task 3.4).
 * =====================================================================
 */
class VisualStyleVariantProposal extends Model
{
    protected $table = 'visual_style_variant_proposals';

    protected $fillable = [
        'base_style_id',
        'proposed_name',
        'proposed_design_type',
        'status',
        'evidence_count',
        'distinct_case_count',
        'evidence_match_ids_json',
        'evidence_mix_ids_json',
        'detected_patterns_json',
        'proposed_dna_diff_json',
        'summary_note',
        'created_style_id',
        'reviewed_by',
        'reviewed_at',
        'review_note',
    ];

    protected $attributes = [
        'status'              => 'pending',
        'evidence_count'      => 0,
        'distinct_case_count' => 0,
    ];

    /** CHỨC NĂNG: Khai báo kiểu dữ liệu cho các cột. */
    protected function casts(): array
    {
        return [
            'base_style_id'           => 'integer',
            'status'                  => VisualStyleVariantProposalStatus::class,
            'evidence_count'          => 'integer',
            'distinct_case_count'     => 'integer',
            'evidence_match_ids_json' => 'array',
            'evidence_mix_ids_json'   => 'array',
            'detected_patterns_json'  => 'array',
            'proposed_dna_diff_json'  => 'array',
            'created_style_id'        => 'integer',
            'reviewed_by'             => 'integer',
            'reviewed_at'             => 'datetime',
        ];
    }

    /** CHỨC NĂNG: Style gốc của đề xuất. */
    public function baseStyle(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'base_style_id');
    }

    /** CHỨC NĂNG: Style được tạo khi duyệt đề xuất. */
    public function createdStyle(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'created_style_id');
    }
}
