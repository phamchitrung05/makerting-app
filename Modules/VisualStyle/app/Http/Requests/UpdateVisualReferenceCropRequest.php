<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi cập nhật vùng cắt ảnh tham chiếu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class UpdateVisualReferenceCropRequest extends FormRequest
{
    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả bộ luật kiểm tra dữ liệu.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'crop_rect'        => ['nullable', 'array'],
            'crop_rect.x'      => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.y'      => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.width'  => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'crop_rect.height' => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'reanalyze'        => ['nullable', 'boolean'],
            'design_type'      => ['nullable', 'string', 'max:32'],
        ];
    }
}
