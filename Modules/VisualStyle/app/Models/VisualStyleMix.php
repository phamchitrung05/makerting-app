<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_style_mixes` — Lưu bản phối DNA 3 lớp
 * (Style + Brief + Print Profile) theo `(case_id, brief_version)` để
 * giữ cố định phong cách/bố cục khi khách chỉ sửa chi tiết nhỏ (vd SĐT)
 * và không bao giờ làm thay đổi Style gốc đã phát hành.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu các trường JSON 3 lớp, cờ khóa và Enum `status`.
 * - style(): quan hệ `BelongsTo` về `VisualStyle` nền.
 * - scopeForCase(): lọc tất cả phiên bản bản phối thuộc 1 `case_id`.
 * - isLocked(): kiểm tra bản phối đã bị người dùng khóa cố định chưa.
 * =====================================================================
 */
class VisualStyleMix extends Model
{
    protected $table = 'visual_style_mixes';

    protected $fillable = [
        'case_id',
        'brief_version',
        'style_id',
        'style_version',
        'design_type',
        'brief_json',
        'dna_sources_json',
        'overrides_json',
        'print_profile_json',
        'resolved_dna_json',
        'warnings_json',
        'status',
        'locked_by_user',
        'locked_by',
        'locked_at',
        'created_by',
    ];

    protected $attributes = [
        'brief_version'  => 1,
        'status'         => 'draft',
        'locked_by_user' => false,
    ];

    /**
     * CHỨC NĂNG: Ép kiểu dữ liệu số học, JSON 3 lớp, cờ khóa và Enum `status`.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'brief_version'      => 'integer',
            'style_id'           => 'integer',
            'style_version'      => 'integer',
            'brief_json'         => 'array',
            'dna_sources_json'   => 'array',
            'overrides_json'     => 'array',
            'print_profile_json' => 'array',
            'resolved_dna_json'  => 'array',
            'warnings_json'      => 'array',
            'status'             => VisualStyleMixStatus::class,
            'locked_by_user'     => 'boolean',
            'locked_by'          => 'integer',
            'locked_at'          => 'datetime',
            'created_by'         => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ về `VisualStyle` nền được chọn cho bản phối này.
     * INPUT : không. OUTPUT: BelongsTo<VisualStyle, VisualStyleMix>. SIDE EFFECT: không.
     */
    public function style(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'style_id');
    }

    /**
     * CHỨC NĂNG: Lọc danh sách bản phối của một `case_id` sắp từ phiên bản mới nhất.
     * INPUT : Builder $query, string $caseId. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForCase(Builder $query, string $caseId): Builder
    {
        return $query->where('case_id', trim($caseId))->orderByDesc('brief_version');
    }

    /**
     * CHỨC NĂNG: Kiểm tra bản phối đang ở trạng thái khóa cố định hay chưa.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function isLocked(): bool
    {
        return (bool) $this->locked_by_user || $this->status === VisualStyleMixStatus::Locked;
    }
}
