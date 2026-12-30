<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualIngredientCategory;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi lưu ảnh đã chọn từ kết quả tìm kiếm.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class ImportVisualIngredientRequest extends FormRequest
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
            'ingredient_category'       => ['required', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'items'                     => ['required', 'array', 'min:1', 'max:30'],
            'items.*.image_url'         => ['required', 'string', 'max:1500'],
            'items.*.title'             => ['nullable', 'string', 'max:200'],
            'items.*.source_link'       => ['nullable', 'string', 'max:1500'],
            'items.*.external_source_id'=> ['nullable', 'string', 'max:100'],
            'items.*.pinterest_board_id'=> ['nullable', 'integer', 'min:1'],
            'items.*.tags'              => ['nullable', 'array'],
        ];
    }
}
