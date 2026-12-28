<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Imposition\Enums\ImpositionShape;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate tham số ghi đè tùy chọn khi chạy
 * xem trước bố cục (`POST .../projects/{project}/preview-layout`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): trả `true` (quyền kiểm soát bởi middleware route).
 * - rules(): luật kiểm tra các tham số tạm thời (hình dạng, kích thước, chất liệu, số lượng).
 * =====================================================================
 */
class PreviewLayoutRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép tiếp tục vì route đã kiểm soát quyền.
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả quy tắc kiểm tra các tham số override tùy chọn cho preview layout.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shape'             => ['nullable', 'string', Rule::in(ImpositionShape::values())],
            'width_mm'          => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'height_mm'         => ['nullable', 'numeric', 'min:5', 'max:1000'],
            'offset_mm'         => ['nullable', 'numeric', 'min:-5', 'max:15'],
            'bleed_mm'          => ['nullable', 'numeric', 'min:0', 'max:10'],
            'gap_x_mm'          => ['nullable', 'numeric', 'min:0', 'max:50'],
            'gap_y_mm'          => ['nullable', 'numeric', 'min:0', 'max:50'],
            'dimension_mode'    => ['nullable', 'string', Rule::in(['cut_size', 'artwork_size'])],
            'layout_mode'       => ['nullable', 'string', Rule::in(['auto', 'grid_0', 'grid_90', 'guillotine_2block', 'circle_grid', 'honeycomb_h', 'honeycomb_v', 'honeycomb_var_h', 'honeycomb_var_v', 'freeform_pair_180'])],
            'multi_item_policy'  => ['nullable', 'string', Rule::in(['separate_sheets', 'combined_sheets'])],
            'cutline_style'      => ['nullable', 'string', Rule::in(['per_item', 'shared_grid'])],
            'cutline_overcut_mm' => ['nullable', 'numeric', 'min:0', 'max:5'],
            'material'           => ['nullable', 'string', 'max:60'],
            'quantity'          => ['nullable', 'integer', 'min:1', 'max:1000000'],
        ];
    }
}
