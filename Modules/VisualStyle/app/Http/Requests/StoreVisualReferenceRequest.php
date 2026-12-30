<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi tạo ảnh tham chiếu.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class StoreVisualReferenceRequest extends FormRequest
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
            'media_asset_id'       => ['required', 'integer', 'exists:media_assets,id'],
            'title'                => ['nullable', 'string', 'max:180'],
            'ingredient_category'  => ['nullable', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'source_type'          => ['nullable', 'string', 'in:' . implode(',', VisualReferenceSource::values())],
            'source_url'           => ['nullable', 'string', 'max:1000'],
            'external_source_id'   => ['nullable', 'string', 'max:100'],
            'order_id'             => ['nullable', 'integer', 'min:1'],
            'source_note'          => ['nullable', 'string', 'max:2000'],
            'tags'                 => ['nullable', 'array'],
            'tags.*'               => ['string', 'max:60'],
            'usage_scope'          => ['nullable', 'string', 'in:' . implode(',', VisualReferenceUsageScope::values())],
            'allow_image_gen_ref'  => ['nullable', 'boolean'],
            'crop_rect'            => ['nullable', 'array'],
            'crop_rect.x'          => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.y'          => ['required_with:crop_rect', 'numeric', 'between:0,1'],
            'crop_rect.width'      => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'crop_rect.height'     => ['required_with:crop_rect', 'numeric', 'between:0.01,1'],
            'duplicate_family_key' => ['nullable', 'string', 'max:80'],
            'run_analysis'         => ['nullable', 'boolean'],
            'design_type'          => ['nullable', 'string', 'max:32'],
        ];
    }
}
