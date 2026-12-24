<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Customer\Models\Customer;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;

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
        $customerIdRules = ['sometimes', 'nullable', 'integer', 'min:1'];
        if (class_exists(Customer::class)) {
            $customerIdRules[] = Rule::exists('customers', 'id');
        }

        $shippingDirectoryBound = interface_exists(ShippingDirectoryContract::class)
            && app()->bound(ShippingDirectoryContract::class);

        $shippingMethodIdRules = ['sometimes', 'nullable', 'integer', 'min:1'];
        if ($shippingDirectoryBound) {
            $shippingMethodIdRules[] = Rule::exists('shipping_methods', 'id')->whereNull('deleted_at');
        }

        $shippingDriverIdRules = ['sometimes', 'nullable', 'integer', 'min:1'];
        if ($shippingDirectoryBound) {
            $shippingDriverIdRules[] = Rule::exists('shipping_drivers', 'id')->whereNull('deleted_at');
        }

        return [
            'customer_id'                 => $customerIdRules,
            'create_customer'             => ['sometimes', 'boolean'],
            'conversation_id'             => ['sometimes', 'nullable', 'integer', 'min:1'],
            'customer_name'               => ['sometimes', 'required', 'string', 'max:191'],
            'customer_brand_name'         => ['sometimes', 'nullable', 'string', 'max:191'],
            'customer_phone'              => [Rule::requiredIf($this->boolean('create_customer')), 'sometimes', 'nullable', 'string', 'max:30'],
            'customer_address'            => ['sometimes', 'nullable', 'string', 'max:5000'],
            'customer_note'               => ['sometimes', 'nullable', 'string', 'max:10000'],
            'status'                      => ['sometimes', 'string', Rule::in(array_column(OrderStatus::cases(), 'value'))],
            'payment_status'              => ['sometimes', 'string', Rule::in(array_column(OrderPaymentStatus::cases(), 'value'))],
            'payment_method'              => ['sometimes', 'nullable', 'string', Rule::in(array_column(OrderPaymentMethod::cases(), 'value'))],
            'source'                      => ['sometimes', 'string', Rule::in(array_column(OrderSource::cases(), 'value'))],
            'order_type'                  => ['sometimes', 'string', Rule::in(array_column(OrderType::cases(), 'value'))],
            'is_urgent'                   => ['sometimes', 'boolean'],
            'delivery_type'               => ['sometimes', 'nullable', 'string', 'max:40'],
            'shipping_method'             => ['sometimes', 'nullable', 'string', 'max:40'],
            'shipping_method_id'          => $shippingMethodIdRules,
            'shipping_driver_id'          => $shippingDriverIdRules,
            'driver_name'                 => ['sometimes', 'nullable', 'string', 'max:150'],
            'driver_phone'                => ['sometimes', 'nullable', 'string', 'max:50'],
            'driver_vehicle_plate'        => ['sometimes', 'nullable', 'string', 'max:40'],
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
            'items.*.product_name'        => ['required_without_all:items.*.product_id,items.*.product_variant_id', 'nullable', 'string', 'max:191'],
            'items.*.variant_name'        => ['nullable', 'string', 'max:191'],
            'items.*.sku'                 => ['nullable', 'string', 'max:80'],
            'items.*.unit'                => ['nullable', 'string', 'max:50'],
            'items.*.quantity'            => ['required', 'integer', 'min:1'],
            'items.*.unit_price'          => ['required_without_all:items.*.product_id,items.*.product_variant_id', 'nullable', 'numeric', 'min:0'],
            'items.*.specifications_note'    => ['nullable', 'string', 'max:1000'],
            'items.*.note'                   => ['nullable', 'string', 'max:2000'],
            'items.*.product_service_id'     => ['nullable', 'integer', 'min:1'],
            'items.*.attachment_media_ids'   => ['sometimes', 'nullable', 'array', 'max:20'],
            'items.*.attachment_media_ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'customer_id.exists'                        => 'Khách hàng được chọn không tồn tại trong hệ thống.',
            'shipping_method_id.exists'                 => 'Phương thức vận chuyển được chọn không tồn tại.',
            'shipping_driver_id.exists'                 => 'Tài xế được chọn không tồn tại.',
            'customer_name.required'                    => 'Vui lòng nhập tên khách hàng.',
            'customer_phone.required'                   => 'Vui lòng nhập số điện thoại khách hàng.',
            'order_type.in'                             => 'Loại đơn hàng không hợp lệ (chỉ chấp nhận lấy 1 lần hoặc ký gửi).',
            'items.min'                                 => 'Đơn hàng phải có ít nhất 1 sản phẩm.',
            'items.*.product_name.required_without_all' => 'Vui lòng nhập tên sản phẩm cho tất cả các dòng.',
            'items.*.quantity.min'                      => 'Số lượng sản phẩm tối thiểu là 1.',
            'items.*.unit_price.required_without_all'   => 'Vui lòng nhập đơn giá cho từng sản phẩm.',
        ];
    }
}
