<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate danh sách ID đơn hàng cần in hàng loạt.
 * =====================================================================
 *
 * Endpoint: POST /api/v1/admin/order/orders/print-batch
 * =====================================================================
 */
class PrintOrdersBatchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Chỉ chấp nhận 1–50 ID nguyên dương không trùng.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'ids'   => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'integer', 'min:1', 'distinct'],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho API in hàng loạt.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ids.required'  => 'Vui lòng chọn ít nhất một đơn hàng để in.',
            'ids.array'     => 'Danh sách đơn hàng không hợp lệ.',
            'ids.min'       => 'Vui lòng chọn ít nhất một đơn hàng để in.',
            'ids.max'       => 'Chỉ được in tối đa 50 đơn hàng mỗi lần.',
            'ids.*.integer' => 'ID đơn hàng phải là số nguyên dương.',
            'ids.*.min'     => 'ID đơn hàng phải là số nguyên dương.',
            'ids.*.distinct' => 'Danh sách ID đơn hàng không được trùng lặp.',
        ];
    }
}
