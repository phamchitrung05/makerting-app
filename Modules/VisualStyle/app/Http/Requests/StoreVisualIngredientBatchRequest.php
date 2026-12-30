<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi lưu nhanh lô ảnh vào kho chất liệu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class StoreVisualIngredientBatchRequest extends FormRequest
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
            'media_asset_ids'     => ['required', 'array', 'min:1', 'max:30'],
            'media_asset_ids.*'   => ['required', 'integer', 'exists:media_assets,id'],
            'ingredient_category' => ['required', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'source_type'         => ['nullable', 'string', 'in:' . implode(',', VisualReferenceSource::values())],
            'title_prefix'        => ['nullable', 'string', 'max:140'],
            'tags'                => ['nullable', 'array'],
            'tags.*'              => ['string', 'max:60'],
            'run_analysis'        => ['nullable', 'boolean'],
            'design_type'         => ['nullable', 'string', 'in:' . implode(',', VisualDesignType::values())],
        ];
    }
}
