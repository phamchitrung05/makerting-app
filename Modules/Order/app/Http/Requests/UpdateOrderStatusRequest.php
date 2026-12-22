<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu khi chuyển nhanh trạng thái đơn hàng.
 * =====================================================================
 */
class UpdateOrderStatusRequest extends FormRequest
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
            'status'         => ['sometimes', 'string', Rule::in(array_column(OrderStatus::cases(), 'value'))],
            'payment_status' => ['sometimes', 'string', Rule::in(array_column(OrderPaymentStatus::cases(), 'value'))],
            'paid_amount'    => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'cancel_reason'  => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_urgent'      => ['sometimes', 'boolean'],
        ];
    }
}
