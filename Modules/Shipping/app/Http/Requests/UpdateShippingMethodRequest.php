<?php

namespace Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate khi cập nhật phương thức vận chuyển cố định.
 * =====================================================================
 */
class UpdateShippingMethodRequest extends FormRequest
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
            'name'            => ['sometimes', 'required', 'string', 'max:120'],
            'default_fee'     => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'requires_driver' => ['sometimes', 'boolean'],
            'note'            => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_active'       => ['sometimes', 'boolean'],
            'sort_order'      => ['sometimes', 'nullable', 'integer', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập tên phương thức vận chuyển.',
        ];
    }
}
