<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu tạo mới phôi khổ giấy &
 * file `.pdf` bon / `.plt` mẫu (`POST /api/v1/admin/imposition/presets`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép đi qua (kiểm quyền Spatie thực hiện ở middleware route).
 * - rules(): khai báo luật validate kích thước, lề và tệp tải lên.
 * =====================================================================
 */
class StoreSheetPresetRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Chấp thuận request ở tầng FormRequest (route đã gắn `permission:imposition.manage_presets`).
     * INPUT : không. OUTPUT: bool. SIDE EFFECT: không.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả bộ luật validate đầu vào khi tạo phôi khổ giấy mới.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'              => ['required', 'string', 'max:120'],
            'code'              => ['nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'width_mm'          => ['required_without_all:template_pdf,template_plt', 'nullable', 'numeric', 'min:20', 'max:2000'],
            'height_mm'         => ['required_without_all:template_pdf,template_plt', 'nullable', 'numeric', 'min:20', 'max:2000'],
            'margin_top_mm'     => ['nullable', 'numeric', 'min:0', 'max:200'],
            'margin_right_mm'   => ['nullable', 'numeric', 'min:0', 'max:200'],
            'margin_bottom_mm'  => ['nullable', 'numeric', 'min:0', 'max:200'],
            'margin_left_mm'    => ['nullable', 'numeric', 'min:0', 'max:200'],
            'default_gap_mm'    => ['nullable', 'numeric', 'min:0', 'max:50'],
            'is_default'        => ['nullable', 'boolean'],
            'is_active'         => ['nullable', 'boolean'],
            'extract_clean_pdf' => ['nullable', 'boolean'],
            'template_pdf'      => ['nullable', 'file', 'mimes:pdf', 'max:25600'],
            'template_plt'      => ['nullable', 'file', 'max:10240'],
        ];
    }
}
