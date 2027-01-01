<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi cập nhật vùng cắt ảnh tham chiếu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules(), after() kiểm tra ảnh cần cắt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): INPUT: Vùng cắt. OUTPUT: Dữ liệu hợp lệ hoặc lỗi 422.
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

    /** CHỨC NĂNG: Chặn cắt bảng màu nhập tay. INPUT: Chất liệu trên route. OUTPUT: Lỗi vùng cắt nếu thiếu ảnh. */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $ref = $this->route('reference');
            if ($ref->ingredient_category === VisualIngredientCategory::ColorPalette->value && $ref->media_asset_id === null) {
                $validator->errors()->add('crop_rect', 'Bảng màu nhập tay không có ảnh để cắt.');
            } elseif ($ref->ingredient_category === VisualIngredientCategory::ColorPalette->value && $ref->status === VisualReference::STATUS_REVOKED) {
                $validator->errors()->add('crop_rect', 'Bảng màu đã bị thu hồi.');
            }
        }];
    }
}
