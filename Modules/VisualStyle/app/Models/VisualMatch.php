<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\VisualStyle\Enums\VisualMatchDecision;
use Modules\VisualStyle\Enums\VisualMatchFeedbackReason;
use Modules\VisualStyle\Enums\VisualMatchQueryMode;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_matches` — Lưu lịch sử truy vấn tìm kiếm
 * Style (Top 3 đề xuất, điểm từng kênh RRF, lựa chọn cuối và phản hồi vận
 * hành của nhân viên cho Giai đoạn 3).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu JSON ứng viên/ràng buộc, thời gian và các BackedEnum.
 * - selectedStyle(): quan hệ `BelongsTo` về Style được chọn cuối cùng.
 * - queryReference(): quan hệ `BelongsTo` về ảnh tham khảo khách gửi (nếu có).
 * - scopeForCase(): lọc lịch sử tìm kiếm theo `case_id`.
 * =====================================================================
 */
class VisualMatch extends Model
{
    protected $table = 'visual_matches';

    protected $fillable = [
        'case_id',
        'query_mode',
        'design_type',
        'query_text',
        'query_reference_id',
        'query_constraints_json',
        'decision',
        'candidates_json',
        'selected_style_id',
        'selected_style_version',
        'selected_by',
        'selected_at',
        'feedback_reason',
        'feedback_note',
        'feedback_by',
        'feedback_at',
        'elapsed_ms',
        'created_by',
    ];

    protected $attributes = [
        'query_mode' => 'text',
        'decision'   => 'matched',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu cột JSON, thời gian và 3 Enum nghiệp vụ tìm kiếm/phản hồi.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'query_mode'             => VisualMatchQueryMode::class,
            'query_reference_id'     => 'integer',
            'query_constraints_json' => 'array',
            'decision'               => VisualMatchDecision::class,
            'candidates_json'        => 'array',
            'selected_style_id'      => 'integer',
            'selected_style_version' => 'integer',
            'selected_by'            => 'integer',
            'selected_at'            => 'datetime',
            'feedback_reason'        => VisualMatchFeedbackReason::class,
            'feedback_by'            => 'integer',
            'feedback_at'            => 'datetime',
            'elapsed_ms'             => 'float',
            'created_by'             => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ về `VisualStyle` được chọn cuối cùng từ danh sách đề xuất.
     * INPUT : không. OUTPUT: BelongsTo<VisualStyle, VisualMatch>. SIDE EFFECT: không.
     */
    public function selectedStyle(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'selected_style_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ về ảnh tham khảo đầu vào (`VisualReference`) nếu truy vấn có ảnh.
     * INPUT : không. OUTPUT: BelongsTo<VisualReference, VisualMatch>. SIDE EFFECT: không.
     */
    public function queryReference(): BelongsTo
    {
        return $this->belongsTo(VisualReference::class, 'query_reference_id');
    }

    /**
     * CHỨC NĂNG: Lọc lịch sử đề xuất Style thuộc một `case_id` từ mới đến cũ.
     * INPUT : Builder $query, string $caseId. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForCase(Builder $query, string $caseId): Builder
    {
        return $query->where('case_id', trim($caseId))->orderByDesc('id');
    }
}
