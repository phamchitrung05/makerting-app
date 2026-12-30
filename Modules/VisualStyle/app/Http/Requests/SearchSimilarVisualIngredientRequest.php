<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualIngredientCategory;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi tìm ảnh tương tự.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class SearchSimilarVisualIngredientRequest extends FormRequest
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
            'visual_reference_id' => ['nullable', 'integer', 'exists:visual_references,id'],
            'image_url'           => ['nullable', 'string', 'url', 'max:1500'],
            'query_hint'          => ['nullable', 'string', 'max:500'],
            'ingredient_category' => ['nullable', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'limit'               => ['nullable', 'integer', 'min:1', 'max:60'],
        ];
    }
}
