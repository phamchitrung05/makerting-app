<?php

namespace Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate khi cập nhật hồ sơ tài xế / nhà xe.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON payload từ `PUT/PATCH /api/v1/admin/shipping/drivers/{shippingDriver}`.
 * - OUTPUT: Mảng dữ liệu hợp lệ hoặc lỗi HTTP 422.
 * =====================================================================
 */
class UpdateShippingDriverRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'shipping_method_id' => ['sometimes', 'nullable', 'integer', Rule::exists('shipping_methods', 'id')->whereNull('deleted_at')],
            'name'               => ['sometimes', 'required', 'string', 'max:150'],
            'phone'              => ['sometimes', 'required', 'string', 'max:50'],
            'vehicle_plate'      => ['sometimes', 'nullable', 'string', 'max:40'],
            'vehicle_type'       => ['sometimes', 'nullable', 'string', 'max:80'],
            'note'               => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_active'          => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'shipping_method_id.exists' => 'Phương thức vận chuyển được chọn không tồn tại.',
            'name.required'             => 'Vui lòng nhập tên tài xế hoặc nhà xe.',
            'phone.required'            => 'Vui lòng nhập số điện thoại liên hệ.',
        ];
    }
}
