<?php

namespace Modules\Imposition\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `imposition_sheet_presets`.
 * =====================================================================
 *
 * Lưu cấu hình phôi khổ giấy chuẩn (33×42, 33×48...) kèm đường dẫn `.pdf`
 * chứa bon, `.plt` mẫu cắt, vùng an toàn `safe_box_json`, 4 dấu bon và
 * cấu hình đường bế đã phân tích từ Python Graphics Engine.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu số học, mảng JSON và boolean.
 * - projects(): quan hệ `HasMany` tới các phiên bình sử dụng phôi này.
 * - scopeActive(): lọc các phôi khổ giấy đang bật sử dụng.
 * - toEngineSheetSpec(): chuyển cấu hình phôi sang payload `sheet` cho Engine.
 * =====================================================================
 */
class ImpositionSheetPreset extends Model
{
    protected $table = 'imposition_sheet_presets';

    protected $fillable = [
        'name',
        'code',
        'width_mm',
        'height_mm',
        'margin_top_mm',
        'margin_right_mm',
        'margin_bottom_mm',
        'margin_left_mm',
        'safe_box_json',
        'default_gap_mm',
        'template_pdf_path',
        'template_plt_path',
        'marks_json',
        'plt_profile_json',
        'cut_layer_config_json',
        'is_default',
        'is_active',
    ];

    /**
     * CHỨC NĂNG: Ép kiểu dữ liệu số học, JSON và cờ boolean cho bảng phôi khổ giấy.
     * INPUT : không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'width_mm'              => 'float',
            'height_mm'             => 'float',
            'margin_top_mm'         => 'float',
            'margin_right_mm'       => 'float',
            'margin_bottom_mm'      => 'float',
            'margin_left_mm'        => 'float',
            'default_gap_mm'        => 'float',
            'safe_box_json'         => 'array',
            'marks_json'            => 'array',
            'plt_profile_json'      => 'array',
            'cut_layer_config_json' => 'array',
            'is_default'            => 'boolean',
            'is_active'             => 'boolean',
        ];
    }

    /**
     * CHỨC NĂNG: Danh sách phiên bình file đang sử dụng phôi khổ giấy này.
     * INPUT : không. OUTPUT: HasMany<ImpositionProject, ImpositionSheetPreset>. SIDE EFFECT: không.
     */
    public function projects(): HasMany
    {
        return $this->hasMany(ImpositionProject::class, 'sheet_preset_id');
    }

    /**
     * CHỨC NĂNG: Lọc các phôi khổ giấy đang kích hoạt (`is_active = true`).
     * INPUT : Builder $query. OUTPUT: Builder. SIDE EFFECT: không.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * CHỨC NĂNG: Tạo mảng `sheet` chuẩn để truyền trực tiếp vào Python `/layout/calculate`.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toEngineSheetSpec(): array
    {
        $spec = [
            'width_mm'         => (float) $this->width_mm,
            'height_mm'        => (float) $this->height_mm,
            'margin_top_mm'    => (float) $this->margin_top_mm,
            'margin_right_mm'  => (float) $this->margin_right_mm,
            'margin_bottom_mm' => (float) $this->margin_bottom_mm,
            'margin_left_mm'   => (float) $this->margin_left_mm,
        ];

        if (is_array($this->safe_box_json)
            && isset($this->safe_box_json['width'], $this->safe_box_json['height'])
        ) {
            $spec['safe_box_mm'] = [
                'x'      => (float) ($this->safe_box_json['x'] ?? $this->margin_left_mm),
                'y'      => (float) ($this->safe_box_json['y'] ?? $this->margin_top_mm),
                'width'  => (float) $this->safe_box_json['width'],
                'height' => (float) $this->safe_box_json['height'],
            ];

            $rawKeepouts = $this->safe_box_json['keepout_rects'] ?? null;
            if (is_array($rawKeepouts) && $rawKeepouts !== []) {
                $keepouts = [];
                foreach ($rawKeepouts as $rect) {
                    if (is_array($rect) && isset($rect['x'], $rect['y'], $rect['width'], $rect['height'])) {
                        $keepouts[] = [
                            'x'      => (float) $rect['x'],
                            'y'      => (float) $rect['y'],
                            'width'  => (float) $rect['width'],
                            'height' => (float) $rect['height'],
                        ];
                    }
                }
                if ($keepouts !== []) {
                    $spec['keepout_rects_mm'] = $keepouts;
                }
            }
        }

        return $spec;
    }
}
