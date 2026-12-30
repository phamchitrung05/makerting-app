<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualIngredientCategory;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi tìm chất liệu theo chủ đề.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class SearchVisualIngredientTopicRequest extends FormRequest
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
            'query'               => ['required', 'string', 'max:200'],
            'ingredient_category' => ['nullable', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'site_filter'         => ['nullable', 'string', 'max:100'],
            'limit'               => ['nullable', 'integer', 'min:1', 'max:60'],
            'page'                => ['nullable', 'integer', 'min:1', 'max:10'],
            'exclude_terms'       => ['nullable', 'array'],
            'exclude_terms.*'     => ['string', 'max:60'],
        ];
    }
}
