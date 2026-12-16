<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Order\Enums\OrderPaymentMethod;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu xác nhận thu toàn bộ tiền từ phiếu trạng thái đơn.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép mọi request đã qua middleware quyền `order.update`.
 * - rules(): kiểm tra `payment_method` tùy chọn thuộc enum `OrderPaymentMethod`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request (`payment_method`).
 * - OUTPUT: Mảng dữ liệu đã validate.
 * =====================================================================
 */
class CollectOrderPaymentRequest extends FormRequest
{
    /** CHỨC NĂNG: Cho phép đi tiếp sau khi qua middleware phân quyền route. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo rule kiểm tra phương thức thanh toán khi thu toàn bộ.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'payment_method' => ['sometimes', 'nullable', 'string', Rule::in(array_column(OrderPaymentMethod::cases(), 'value'))],
        ];
    }
}
