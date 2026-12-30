<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationStrategy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_exploration_packs` — Lưu 1 bộ phương án
 * phối đa phương án cho 1 `case_id` gốc (gồm 3–7 biến thể ở bảng
 * `visual_exploration_variants` và liên kết tới bản phối chính thức khi
 * khách chốt mẫu).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu ID, JSON, số đếm, chi phí, thời gian và Enum.
 * - variants(): quan hệ `HasMany` tới các biến thể theo `sort_order`, `id`.
 * - selectedVariant(): quan hệ `BelongsTo` tới biến thể đã chốt.
 * - lockedMix(): quan hệ `BelongsTo` tới `VisualStyleMix` đã khóa.
 * - scopeForCase(): lọc bộ phương án theo `case_id` (mới nhất trước).
 * =====================================================================
 */
class VisualExplorationPack extends Model
{
    protected $table = 'visual_exploration_packs';

    protected $fillable = [
        'case_id',
        'customer_id',
        'conversation_id',
        'design_type',
        'brief_text',
        'brief_json',
        'print_profile_json',
        'strategy',
        'variant_count',
        'aspect_ratio',
        'image_model_id',
        'status',
        'selected_variant_id',
        'locked_case_mix_id',
        'selected_feedback',
        'selected_at',
        'generation_attempts',
        'estimated_cost_usd',
        'task_run_id',
        'created_by',
    ];

    protected $attributes = [
        'strategy'            => 'balanced_4',
        'variant_count'       => 4,
        'aspect_ratio'        => '1:1',
        'status'              => 'planned',
        'generation_attempts' => 0,
        'estimated_cost_usd'  => 0,
    ];

    /**
     * CHỨC NĂNG: Ép kiểu các trường ID, JSON, số đếm, chi phí, thời gian và Enum.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'customer_id'         => 'integer',
            'conversation_id'     => 'integer',
            'brief_json'          => 'array',
            'print_profile_json'  => 'array',
            'strategy'            => VisualExplorationStrategy::class,
            'variant_count'       => 'integer',
            'image_model_id'      => 'integer',
            'status'              => VisualExplorationPackStatus::class,
            'selected_variant_id' => 'integer',
            'locked_case_mix_id'  => 'integer',
            'selected_at'         => 'datetime',
            'generation_attempts' => 'integer',
            'estimated_cost_usd'  => 'decimal:6',
            'created_by'          => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới danh sách biến thể thuộc bộ phương án này,
     * sắp theo `sort_order` tăng dần rồi `id` tăng dần.
     * INPUT : không. OUTPUT: HasMany<VisualExplorationVariant, VisualExplorationPack>. SIDE EFFECT: không.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(VisualExplorationVariant::class, 'pack_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới biến thể đã được khách chọn chốt.
     * INPUT : không. OUTPUT: BelongsTo<VisualExplorationVariant, VisualExplorationPack>. SIDE EFFECT: không.
     */
    public function selectedVariant(): BelongsTo
    {
        return $this->belongsTo(VisualExplorationVariant::class, 'selected_variant_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới bản phối DNA chính thức đã khóa cho `case_id` gốc.
     * INPUT : không. OUTPUT: BelongsTo<VisualStyleMix, VisualExplorationPack>. SIDE EFFECT: không.
     */
    public function lockedMix(): BelongsTo
    {
        return $this->belongsTo(VisualStyleMix::class, 'locked_case_mix_id');
    }

    /**
     * CHỨC NĂNG: Lọc danh sách bộ phương án theo `case_id` gốc (mới nhất trước theo `id`).
     * INPUT : Builder $query, string $caseId. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeForCase(Builder $query, string $caseId): Builder
    {
        return $query->where('case_id', trim($caseId))->orderByDesc('id');
    }
}
