<?php

namespace Modules\Imposition\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Imposition\Enums\ImpositionBgMode;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `imposition_items`.
 * =====================================================================
 *
 * Lưu từng mẫu tem (A, B, C...) trong một phiên bình `ImpositionProject`,
 * kèm thông số tách nền Flood-Fill, đường bế SVG và DPI thực tế.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu số lượng, DPI, cờ tách lỗ và Enum `bg_removal_mode`.
 * - project(): quan hệ `BelongsTo` về phiên bình cha `ImpositionProject`.
 * =====================================================================
 */
class ImpositionItem extends Model
{
    protected $table = 'imposition_items';

    protected $fillable = [
        'project_id',
        'sort_order',
        'label',
        'quantity',
        'original_path',
        'processed_path',
        'mask_path',
        'bg_removal_mode',
        'bg_tolerance',
        'remove_inner_holes',
        'border_mm',
        'border_color',
        'border_size_mode',
        'cut_mode',
        'close_gap_mm',
        'bezier_error_mm',
        'trim_width_px',
        'trim_height_px',
        'effective_dpi',
        'contour_svg_path',
        'detected_shape',
        'cutline_validation_json',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu dữ liệu số học, boolean và Enum tách nền cho từng mẫu tem.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'project_id'         => 'integer',
            'sort_order'         => 'integer',
            'quantity'           => 'integer',
            'bg_tolerance'            => 'integer',
            'remove_inner_holes'      => 'boolean',
            'border_mm'               => 'float',
            'close_gap_mm'            => 'float',
            'bezier_error_mm'         => 'float',
            'trim_width_px'           => 'integer',
            'trim_height_px'          => 'integer',
            'effective_dpi'           => 'float',
            'bg_removal_mode'         => ImpositionBgMode::class,
            'cutline_validation_json' => 'array',
        ];
    }

    /**
     * CHỨC NĂNG: Phiên bình file cha sở hữu mẫu tem này.
     * INPUT : không. OUTPUT: BelongsTo<ImpositionProject, ImpositionItem>. SIDE EFFECT: không.
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(ImpositionProject::class, 'project_id');
    }
}
