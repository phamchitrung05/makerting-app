<?php

namespace Modules\Imposition\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu cập nhật phôi khổ giấy
 * (`PUT/PATCH/POST /api/v1/admin/imposition/presets/{preset}`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép đi qua (kiểm quyền Spatie thực hiện ở middleware route).
 * - rules(): khai báo luật validate cập nhật từng phần và tệp `.pdf`/`.plt`.
 * =====================================================================
 */
class UpdateSheetPresetRequest extends FormRequest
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
     * CHỨC NĂNG: Trả bộ luật validate đầu vào khi cập nhật phôi khổ giấy.
     * INPUT : không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'              => ['sometimes', 'required', 'string', 'max:120'],
            'code'              => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/^[a-zA-Z0-9_-]+$/'],
            'width_mm'          => ['sometimes', 'numeric', 'min:20', 'max:2000'],
            'height_mm'         => ['sometimes', 'numeric', 'min:20', 'max:2000'],
            'margin_top_mm'     => ['sometimes', 'numeric', 'min:0', 'max:200'],
            'margin_right_mm'   => ['sometimes', 'numeric', 'min:0', 'max:200'],
            'margin_bottom_mm'  => ['sometimes', 'numeric', 'min:0', 'max:200'],
            'margin_left_mm'    => ['sometimes', 'numeric', 'min:0', 'max:200'],
            'default_gap_mm'    => ['sometimes', 'numeric', 'min:0', 'max:50'],
            'is_default'        => ['sometimes', 'boolean'],
            'is_active'         => ['sometimes', 'boolean'],
            'extract_clean_pdf' => ['sometimes', 'boolean'],
            'template_pdf'      => ['nullable', 'file', 'mimes:pdf', 'max:25600'],
            'template_plt'      => ['nullable', 'file', 'max:10240'],
        ];
    }
}
