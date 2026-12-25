<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate yêu cầu tính bình bài & tạm tính
 * giá theo tờ (`POST /api/v1/admin/imposition/quote`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép đi qua (kiểm quyền Spatie thực hiện ở middleware route).
 * - rules(): khai báo luật validate hình dạng, kích thước, chất liệu và danh sách mẫu.
 * =====================================================================
 */
class QuoteImpositionRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Chấp thuận request ở tầng FormRequest (route đã gắn `permission:imposition.view|imposition.create`).
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả bộ luật validate đầu vào cho API báo giá bình bài nhanh.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shape'             => ['required', 'string', 'max:32'],
            'width_mm'          => ['required', 'numeric', 'min:5', 'max:1500'],
            'height_mm'         => ['nullable', 'numeric', 'min:5', 'max:1500'],
            'material'          => ['nullable', 'string', 'max:80'],
            'quantity'          => ['nullable', 'integer', 'min:1', 'max:10000000'],
            'items'             => ['nullable', 'array', 'max:100'],
            'items.*.label'     => ['required_with:items', 'string', 'max:120'],
            'items.*.quantity'  => ['required_with:items', 'integer', 'min:1', 'max:10000000'],
            'multi_item_policy' => ['nullable', 'in:separate_sheets,combined_sheets'],
            'sheet_preset_id'   => ['nullable', 'integer', 'min:1'],
            'sheet_preset_code' => ['nullable', 'string', 'max:80'],
            'gap_mm'            => ['nullable', 'numeric', 'min:0', 'max:50'],
            'gap_x_mm'          => ['nullable', 'numeric', 'min:0', 'max:50'],
            'gap_y_mm'          => ['nullable', 'numeric', 'min:0', 'max:50'],
            'offset_mm'         => ['nullable', 'numeric', 'min:-5', 'max:20'],
            'bleed_mm'          => ['nullable', 'numeric', 'min:0', 'max:10'],
            'dimension_mode'    => ['nullable', 'in:cut_size,artwork_size'],
            'layout_mode'       => ['nullable', 'string', 'max:40'],
        ];
    }
}
