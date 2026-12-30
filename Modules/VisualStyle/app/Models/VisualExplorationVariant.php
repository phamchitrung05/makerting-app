<?php

namespace Modules\VisualStyle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `visual_exploration_variants` — Lưu từng biến thể
 * (slot A..G) trong 1 bộ phương án, kèm `branch_case_id` riêng dùng làm
 * `visual_style_mixes.case_id` và công thức phối nguyên liệu DNA.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu ID, JSON, cờ chọn, thứ tự và Enum.
 * - pack(): quan hệ `BelongsTo` về `VisualExplorationPack`.
 * - mix(): quan hệ `BelongsTo` về `VisualStyleMix`.
 * - style(): quan hệ `BelongsTo` về `VisualStyle`.
 * - mediaAsset(): quan hệ `BelongsTo` về `MediaAsset`.
 * - makeBranchCaseId(): tạo `branch_case_id` chuẩn hóa ≤ 120 ký tự.
 * =====================================================================
 */
class VisualExplorationVariant extends Model
{
    public const BRANCH_CASE_ID_MAX_LENGTH = 120;

    protected $table = 'visual_exploration_variants';

    protected $fillable = [
        'pack_id',
        'slot_code',
        'branch_case_id',
        'label',
        'angle_key',
        'visual_style_mix_id',
        'style_id',
        'dna_sources_json',
        'rationale_text',
        'compiled_prompt_text',
        'negative_prompt_text',
        'media_asset_id',
        'ai_run_id',
        'status',
        'error_message',
        'is_selected',
        'sort_order',
    ];

    protected $attributes = [
        'status'      => 'planned',
        'is_selected' => false,
        'sort_order'  => 0,
    ];

    /**
     * CHỨC NĂNG: Ép kiểu các trường ID, JSON, cờ chọn, thứ tự và Enum.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'pack_id'             => 'integer',
            'angle_key'           => VisualExplorationAngle::class,
            'visual_style_mix_id' => 'integer',
            'style_id'            => 'integer',
            'dna_sources_json'    => 'array',
            'media_asset_id'      => 'integer',
            'status'              => VisualExplorationVariantStatus::class,
            'is_selected'         => 'boolean',
            'sort_order'          => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ về bộ phương án chứa biến thể này.
     * INPUT : không. OUTPUT: BelongsTo<VisualExplorationPack, VisualExplorationVariant>. SIDE EFFECT: không.
     */
    public function pack(): BelongsTo
    {
        return $this->belongsTo(VisualExplorationPack::class, 'pack_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ về bản phối DNA (`VisualStyleMix`) gắn với biến thể này.
     * INPUT : không. OUTPUT: BelongsTo<VisualStyleMix, VisualExplorationVariant>. SIDE EFFECT: không.
     */
    public function mix(): BelongsTo
    {
        return $this->belongsTo(VisualStyleMix::class, 'visual_style_mix_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ về `VisualStyle` nền được dùng cho biến thể này.
     * INPUT : không. OUTPUT: BelongsTo<VisualStyle, VisualExplorationVariant>. SIDE EFFECT: không.
     */
    public function style(): BelongsTo
    {
        return $this->belongsTo(VisualStyle::class, 'style_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ về `MediaAsset` chứa ảnh đã sinh của biến thể này.
     * INPUT : không. OUTPUT: BelongsTo<MediaAsset, VisualExplorationVariant>. SIDE EFFECT: không.
     */
    public function mediaAsset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_asset_id');
    }

    /**
     * CHỨC NĂNG: Tạo `branch_case_id` dạng `<caseId>:pack-<packId>:slot-<SLOT>`
     * dài tối đa 120 ký tự (chỉ cắt phần `caseId` bằng `mb_substr`, giữ nguyên đuôi).
     * INPUT : string $caseId, int $packId, string $slotCode.
     * OUTPUT: string (độ dài ≤ 120 ký tự UTF-8). SIDE EFFECT: không.
     */
    public static function makeBranchCaseId(string $caseId, int $packId, string $slotCode): string
    {
        $normalizedCaseId = trim($caseId);
        $normalizedSlot = strtoupper(trim($slotCode));
        $suffix = sprintf(':pack-%d:slot-%s', $packId, $normalizedSlot);
        $maxCaseLength = max(0, self::BRANCH_CASE_ID_MAX_LENGTH - mb_strlen($suffix, 'UTF-8'));

        return mb_substr($normalizedCaseId, 0, $maxCaseLength, 'UTF-8').$suffix;
    }
}
