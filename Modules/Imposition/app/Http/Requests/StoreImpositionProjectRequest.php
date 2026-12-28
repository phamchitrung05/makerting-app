<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Imposition\Enums\ImpositionShape;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu tạo mới phiên bình file
 * (`POST /api/v1/admin/imposition/projects`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): luôn trả `true` (quyền kiểm soát bởi middleware `permission:imposition.create`).
 * - rules(): quy tắc kiểm tra kích thước tem, hình dạng, phôi giấy, khe bế và chính sách ghép mẫu.
 * =====================================================================
 */
class StoreImpositionProjectRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép đi tiếp vì route đã áp dụng middleware kiểm soát quyền RBAC.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả tập luật validation cho dữ liệu khởi tạo phiên bình.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'title'             => ['nullable', 'string', 'max:255'],
            'sheet_preset_id'   => ['nullable', 'integer', 'exists:imposition_sheet_presets,id'],
            'order_id'          => ['nullable', 'integer', 'min:1'],
            'shape'             => ['nullable', 'string', Rule::in(ImpositionShape::values())],
            'width_mm'          => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'height_mm'         => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'offset_mm'         => ['nullable', 'numeric', 'min:-5', 'max:15'],
            'bleed_mm'          => ['nullable', 'numeric', 'min:0', 'max:10'],
            'gap_x_mm'          => ['nullable', 'numeric', 'min:0', 'max:50'],
            'gap_y_mm'          => ['nullable', 'numeric', 'min:0', 'max:50'],
            'layout_mode'       => ['nullable', 'string', Rule::in(['auto', 'grid_0', 'grid_90', 'guillotine_2block', 'circle_grid', 'honeycomb_h', 'honeycomb_v', 'honeycomb_var_h', 'honeycomb_var_v', 'freeform_pair_180'])],
            'multi_item_policy'  => ['nullable', 'string', Rule::in(['separate_sheets', 'combined_sheets'])],
            'cutline_style'      => ['nullable', 'string', Rule::in(['per_item', 'shared_grid'])],
            'cutline_overcut_mm' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'is_saved'           => ['nullable', 'boolean'],
        ];
    }
}
