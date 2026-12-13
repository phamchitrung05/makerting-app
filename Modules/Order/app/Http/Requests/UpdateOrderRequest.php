<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi cập nhật đơn hàng (`Order`).
 * =====================================================================
 */
class UpdateOrderRequest extends FormRequest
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
            'customer_id'                 => ['sometimes', 'nullable', 'integer', 'min:1'],
            'conversation_id'             => ['sometimes', 'nullable', 'integer', 'min:1'],
            'customer_name'               => ['sometimes', 'required', 'string', 'max:191'],
            'customer_phone'              => ['sometimes', 'nullable', 'string', 'max:40'],
            'customer_address'            => ['sometimes', 'nullable', 'string', 'max:1000'],
            'status'                      => ['sometimes', 'string', Rule::in(array_column(OrderStatus::cases(), 'value'))],
            'payment_status'              => ['sometimes', 'string', Rule::in(array_column(OrderPaymentStatus::cases(), 'value'))],
            'payment_method'              => ['sometimes', 'nullable', 'string', Rule::in(array_column(OrderPaymentMethod::cases(), 'value'))],
            'source'                      => ['sometimes', 'string', Rule::in(array_column(OrderSource::cases(), 'value'))],
            'delivery_type'               => ['sometimes', 'nullable', 'string', 'max:40'],
            'shipping_method'             => ['sometimes', 'nullable', 'string', 'max:40'],
            'shipping_tracking_code'      => ['sometimes', 'nullable', 'string', 'max:100'],
            'discount_amount'             => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'shipping_fee'                => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'paid_amount'                 => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'expected_delivery_at'        => ['sometimes', 'nullable', 'date'],
            'cancel_reason'               => ['sometimes', 'nullable', 'string', 'max:255'],
            'note'                        => ['sometimes', 'nullable', 'string', 'max:2000'],
            'internal_note'               => ['sometimes', 'nullable', 'string', 'max:2000'],
            'attachment_media_ids'        => ['sometimes', 'nullable', 'array', 'max:20'],
            'attachment_media_ids.*'      => ['integer', 'min:1'],
            'items'                       => ['sometimes', 'array', 'min:1'],
            'items.*.product_id'          => ['nullable', 'integer', 'min:1'],
            'items.*.product_variant_id'  => ['nullable', 'integer', 'min:1'],
            'items.*.product_name'        => ['required', 'string', 'max:191'],
            'items.*.variant_name'        => ['nullable', 'string', 'max:191'],
            'items.*.sku'                 => ['nullable', 'string', 'max:80'],
            'items.*.unit'                => ['nullable', 'string', 'max:50'],
            'items.*.quantity'            => ['required', 'integer', 'min:1'],
            'items.*.unit_price'          => ['required', 'numeric', 'min:0'],
            'items.*.specifications_note' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_name.required'        => 'Vui lòng nhập tên khách hàng.',
            'items.min'                     => 'Đơn hàng phải có ít nhất 1 sản phẩm.',
            'items.*.product_name.required' => 'Vui lòng nhập tên sản phẩm cho tất cả các dòng.',
            'items.*.quantity.min'          => 'Số lượng sản phẩm tối thiểu là 1.',
        ];
    }
}
