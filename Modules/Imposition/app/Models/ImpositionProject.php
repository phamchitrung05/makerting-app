<?php

namespace Modules\Imposition\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Enums\ImpositionShape;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `imposition_projects`.
 * =====================================================================
 *
 * Đại diện cho 1 phiên bình file in ấn (1 kích thước, 1 hình dạng, 1 phôi giấy,
 * có thể chứa 1 hoặc nhiều mẫu `imposition_items` tách tờ riêng).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu kích thước, JSON kết quả và Enum `shape`/`status`.
 * - sheetPreset(): quan hệ `BelongsTo` về phôi khổ giấy đang dùng.
 * - items(): quan hệ `HasMany` danh sách mẫu tem theo `sort_order`.
 * =====================================================================
 */
class ImpositionProject extends Model
{
    protected $table = 'imposition_projects';

    protected $fillable = [
        'code',
        'title',
        'order_id',
        'sheet_preset_id',
        'shape',
        'width_mm',
        'height_mm',
        'offset_mm',
        'bleed_mm',
        'gap_x_mm',
        'gap_y_mm',
        'layout_mode',
        'multi_item_policy',
        'cutline_style',
        'cutline_overcut_mm',
        'layout_result_json',
        'export_pdf_path',
        'export_plt_path',
        'export_svg_path',
        'status',
        'is_saved',
        'saved_at',
        'last_error',
        'created_by',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu dữ liệu số học, JSON và Enum cho phiên bình file.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'order_id'           => 'integer',
            'sheet_preset_id'    => 'integer',
            'width_mm'           => 'float',
            'height_mm'          => 'float',
            'offset_mm'          => 'float',
            'bleed_mm'           => 'float',
            'gap_x_mm'           => 'float',
            'gap_y_mm'           => 'float',
            'cutline_overcut_mm' => 'float',
            'layout_result_json' => 'array',
            'created_by'         => 'integer',
            'shape'              => ImpositionShape::class,
            'status'             => ImpositionProjectStatus::class,
            'is_saved'           => 'boolean',
            'saved_at'           => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Phôi khổ giấy được gắn cho phiên bình này.
     * INPUT : không. OUTPUT: BelongsTo<ImpositionSheetPreset, ImpositionProject>. SIDE EFFECT: không.
     */
    public function sheetPreset(): BelongsTo
    {
        return $this->belongsTo(ImpositionSheetPreset::class, 'sheet_preset_id');
    }

    /**
     * CHỨC NĂNG: Danh sách các mẫu tem (A, B, C...) trong phiên bình sắp theo `sort_order`.
     * INPUT : không. OUTPUT: HasMany<ImpositionItem, ImpositionProject>. SIDE EFFECT: không.
     */
    public function items(): HasMany
    {
        return $this->hasMany(ImpositionItem::class, 'project_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
