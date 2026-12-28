<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Imposition\Enums\ImpositionShape;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu cập nhật phiên bình file
 * (`PUT/PATCH /api/v1/admin/imposition/projects/{project}`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): luôn trả `true` (RBAC kiểm soát ở tầng route).
 * - rules(): luật kiểm tra từng trường hình học/khổ giấy khi gửi cập nhật.
 * =====================================================================
 */
class UpdateImpositionProjectRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép tiếp tục vì route đã áp dụng middleware kiểm tra quyền.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả luật validation từng phần (`sometimes`) cho phiên bình.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title'             => ['sometimes', 'string', 'max:255'],
            'sheet_preset_id'   => ['sometimes', 'integer', 'exists:imposition_sheet_presets,id'],
            'order_id'          => ['sometimes', 'nullable', 'integer', 'min:1'],
            'shape'             => ['sometimes', 'string', Rule::in(ImpositionShape::values())],
            'width_mm'          => ['sometimes', 'numeric', 'min:5', 'max:1000'],
            'height_mm'         => ['sometimes', 'numeric', 'min:5', 'max:1000'],
            'offset_mm'         => ['sometimes', 'numeric', 'min:-5', 'max:20'],
            'bleed_mm'          => ['sometimes', 'numeric', 'min:0', 'max:10'],
            'gap_x_mm'          => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'gap_y_mm'          => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'layout_mode'       => ['sometimes', 'string', Rule::in(['auto', 'grid_0', 'grid_90', 'guillotine_2block', 'circle_grid', 'honeycomb_h', 'honeycomb_v', 'honeycomb_var_h', 'honeycomb_var_v', 'freeform_pair_180'])],
            'multi_item_policy'  => ['sometimes', 'string', Rule::in(['separate_sheets', 'combined_sheets'])],
            'cutline_style'      => ['sometimes', 'string', Rule::in(['per_item', 'shared_grid'])],
            'cutline_overcut_mm' => ['sometimes', 'numeric', 'min:0', 'max:5'],
            'auto_preview'       => ['sometimes', 'boolean'],
            'material'          => ['sometimes', 'nullable', 'string', 'max:32'],
            'is_saved'          => ['sometimes', 'boolean'],
        ];
    }
}
