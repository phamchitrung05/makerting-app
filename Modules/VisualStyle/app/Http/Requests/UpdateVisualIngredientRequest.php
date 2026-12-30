<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\VisualStyle\Enums\VisualIngredientCategory;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate cập nhật metadata và mô tả tìm kiếm
 * chất liệu (`PATCH /api/v1/admin/visual-style/ingredients/{reference}`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): trả `true` (quyền kiểm soát bởi middleware route).
 * - rules(): luật kiểm tra `title`, `ingredient_category`, `source_note`,
 *   `tags`, `tags.*` và `search_description`.
 * =====================================================================
 */
class UpdateVisualIngredientRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cho phép tiếp tục vì route đã áp dụng middleware RBAC.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: bool.
     * SIDE EFFECT: không.
     * =====================================================================
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả bộ luật validation cho thao tác sửa metadata chất liệu.
     * =====================================================================
     * INPUT : không.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title'               => ['sometimes', 'nullable', 'string', 'max:180'],
            'ingredient_category' => ['sometimes', 'string', Rule::in(VisualIngredientCategory::values())],
            'source_note'         => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tags'                => ['sometimes', 'nullable', 'array'],
            'tags.*'              => ['string', 'max:60'],
            'search_description'  => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
