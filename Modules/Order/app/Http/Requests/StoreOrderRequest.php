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
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi tạo mới đơn hàng (`Order`).
 * =====================================================================
 */
class StoreOrderRequest extends FormRequest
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
        $customerIdRules = ['nullable', 'integer', 'min:1'];
        if (class_exists(Customer::class)) {
            $customerIdRules[] = Rule::exists('customers', 'id');
        }

        $shippingDirectoryBound = interface_exists(ShippingDirectoryContract::class)
            && app()->bound(ShippingDirectoryContract::class);

        $shippingMethodIdRules = ['nullable', 'integer', 'min:1'];
        if ($shippingDirectoryBound) {
            $shippingMethodIdRules[] = Rule::exists('shipping_methods', 'id')->whereNull('deleted_at');
        }

        $shippingDriverIdRules = ['nullable', 'integer', 'min:1'];
        if ($shippingDirectoryBound) {
            $shippingDriverIdRules[] = Rule::exists('shipping_drivers', 'id')->whereNull('deleted_at');
        }

        return [
            'order_code'                  => ['nullable', 'string', 'max:40', 'unique:orders,order_code'],
            'customer_id'                 => $customerIdRules,
            'create_customer'             => ['sometimes', 'boolean'],
            'conversation_id'             => ['nullable', 'integer', 'min:1'],
            'customer_name'               => ['required_without:customer_id', 'nullable', 'string', 'max:191'],
            'customer_brand_name'         => ['nullable', 'string', 'max:191'],
            'customer_phone'              => [Rule::requiredIf($this->boolean('create_customer')), 'nullable', 'string', 'max:30'],
            'customer_address'            => ['nullable', 'string', 'max:5000'],
            'customer_note'               => ['nullable', 'string', 'max:10000'],
            'status'                      => ['sometimes', 'string', Rule::in(array_column(OrderStatus::cases(), 'value'))],
            'payment_status'              => ['sometimes', 'string', Rule::in(array_column(OrderPaymentStatus::cases(), 'value'))],
            'payment_method'              => ['nullable', 'string', Rule::in(array_column(OrderPaymentMethod::cases(), 'value'))],
            'source'                      => ['sometimes', 'string', Rule::in(array_column(OrderSource::cases(), 'value'))],
            'order_type'                  => ['sometimes', 'string', Rule::in(array_column(OrderType::cases(), 'value'))],
            'is_urgent'                   => ['sometimes', 'boolean'],
            'delivery_type'               => ['nullable', 'string', 'max:40'],
            'shipping_method'             => ['nullable', 'string', 'max:40'],
            'shipping_method_id'          => $shippingMethodIdRules,
            'shipping_driver_id'          => $shippingDriverIdRules,
            'driver_name'                 => ['nullable', 'string', 'max:150'],
            'driver_phone'                => ['nullable', 'string', 'max:50'],
            'driver_vehicle_plate'        => ['nullable', 'string', 'max:40'],
            'shipping_tracking_code'      => ['nullable', 'string', 'max:100'],
            'discount_amount'             => ['nullable', 'numeric', 'min:0'],
            'shipping_fee'                => ['nullable', 'numeric', 'min:0'],
            'paid_amount'                 => ['nullable', 'numeric', 'min:0'],
            'expected_delivery_at'        => ['nullable', 'date'],
            'cancel_reason'               => ['nullable', 'string', 'max:255'],
            'note'                        => ['nullable', 'string', 'max:2000'],
            'internal_note'               => ['nullable', 'string', 'max:2000'],
            'attachment_media_ids'        => ['nullable', 'array', 'max:20'],
            'attachment_media_ids.*'      => ['integer', 'min:1'],
            'items'                       => ['required', 'array', 'min:1'],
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
            'items.*.attachment_media_ids'   => ['nullable', 'array', 'max:20'],
            'items.*.attachment_media_ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'order_code.unique'                             => 'Mã đơn hàng này đã tồn tại trong hệ thống.',
            'customer_id.exists'                            => 'Khách hàng được chọn không tồn tại trong hệ thống.',
            'shipping_method_id.exists'                     => 'Phương thức vận chuyển được chọn không tồn tại.',
            'shipping_driver_id.exists'                     => 'Tài xế được chọn không tồn tại.',
            'customer_name.required_without'                => 'Vui lòng chọn khách hàng có sẵn hoặc nhập tên khách hàng mới.',
            'customer_phone.required'                       => 'Vui lòng nhập số điện thoại khách hàng.',
            'order_type.in'                                 => 'Loại đơn hàng không hợp lệ (chỉ chấp nhận lấy 1 lần hoặc ký gửi).',
            'items.required'                                => 'Đơn hàng phải có ít nhất 1 sản phẩm.',
            'items.min'                                     => 'Đơn hàng phải có ít nhất 1 sản phẩm.',
            'items.*.product_name.required_without_all'     => 'Vui lòng nhập tên sản phẩm cho tất cả các dòng.',
            'items.*.quantity.required'                     => 'Vui lòng nhập số lượng sản phẩm.',
            'items.*.quantity.min'                          => 'Số lượng sản phẩm tối thiểu là 1.',
            'items.*.unit_price.required_without_all'       => 'Vui lòng nhập đơn giá cho từng sản phẩm.',
        ];
    }
}
