<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra dữ liệu đầu vào khi đổi ánh xạ Board.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules().
 * =====================================================================
 */
class UpdateVisualPinterestBoardRequest extends FormRequest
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
            'mapped_category' => ['sometimes', 'string', 'in:' . implode(',', VisualIngredientCategory::values())],
            'default_role'    => ['sometimes', 'string', 'in:' . implode(',', VisualReferenceRole::values())],
            'auto_sync'       => ['sometimes', 'boolean'],
        ];
    }
}
