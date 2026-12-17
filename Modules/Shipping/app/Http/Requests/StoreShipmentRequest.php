<?php

namespace Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\ShippingMethodConfig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra dữ liệu khi tạo mới phiếu xuất/giao hàng.
 * =====================================================================
 *
 * Ràng buộc loại phiếu (`consignment_dispatch` | `direct_order`), hình thức giao,
 * cước phí chuyến riêng biệt, danh sách dòng hàng `items` (tối thiểu 1 dòng với
 * `quantity >= 1`) và mảng ảnh chứng từ `proof_media_ids`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép qua Gate đã kiểm ở middleware `permission:shipping.create`.
 * - rules(): trả luật validate cho controller.
 * - messages(): thông báo lỗi tiếng Việt rõ ràng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON payload từ màn hình `ShippingCreate`.
 * - OUTPUT: Mảng dữ liệu đã chuẩn hóa/validated hoặc lỗi HTTP 422.
 * =====================================================================
 */
class StoreShipmentRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cho phép request đi tiếp (quyền đã kiểm tại route middleware).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: bool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo luật validate tạo mới phiếu giao hàng.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function rules(): array
    {
        return [
            'shipment_code'       => ['nullable', 'string', 'max:50', 'unique:shipments,shipment_code'],
            'shipment_type'       => ['required', Rule::in(array_column(ShipmentType::cases(), 'value'))],
            'customer_id'          => ['nullable', 'integer', 'exists:customers,id'],
            'order_id'             => ['nullable', 'integer', 'exists:orders,id'],
            'shipping_method'      => [
                'nullable',
                'string',
                'max:40',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = trim((string) $value);
                    if ($clean === '') {
                        return;
                    }
                    $existsInCatalog = ShippingMethodConfig::withTrashed()->where('code', $clean)->exists();
                    if (! $existsInCatalog && ShippingMethod::tryFrom($clean) === null) {
                        $fail('Hình thức vận chuyển không tồn tại trong danh mục.');
                    }
                },
            ],
            'shipping_method_id'   => ['nullable', 'integer', 'exists:shipping_methods,id'],
            'shipping_driver_id'   => ['nullable', 'integer', 'exists:shipping_drivers,id'],
            'driver_name'          => ['nullable', 'string', 'max:150'],
            'driver_phone'         => ['nullable', 'string', 'max:50'],
            'driver_vehicle_plate' => ['nullable', 'string', 'max:40'],
            'carrier_name'         => ['nullable', 'string', 'max:120'],
            'tracking_code'       => ['nullable', 'string', 'max:120'],
            'recipient_name'      => ['nullable', 'string', 'max:150'],
            'recipient_phone'     => ['nullable', 'string', 'max:50'],
            'shipping_address'    => ['nullable', 'string', 'max:1000'],
            'shipping_fee'        => ['nullable', 'numeric', 'min:0'],
            'status'              => [
                'nullable',
                Rule::in([
                    ShipmentStatus::Pending->value,
                    ShipmentStatus::Dispatched->value,
                    ShipmentStatus::Shipping->value,
                    ShipmentStatus::Delivered->value,
                ]),
            ],
            'expected_at'         => ['nullable', 'date'],
            'note'                => ['nullable', 'string', 'max:2000'],
            'proof_media_ids'     => ['nullable', 'array'],
            'proof_media_ids.*'   => ['integer', 'min:1'],
            'items'               => ['required', 'array', 'min:1'],
            'items.*.customer_stock_id' => ['nullable', 'integer', 'exists:customer_stocks,id'],
            'items.*.order_id'          => ['nullable', 'integer', 'exists:orders,id'],
            'items.*.order_item_id'     => ['nullable', 'integer', 'exists:order_items,id'],
            'items.*.product_name'      => ['nullable', 'string', 'max:255'],
            'items.*.variant_name'      => ['nullable', 'string', 'max:255'],
            'items.*.sku'               => ['nullable', 'string', 'max:120'],
            'items.*.unit'              => ['nullable', 'string', 'max:50'],
            'items.*.quantity'          => ['required', 'integer', 'min:1'],
            'items.*.note'              => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt dễ hiểu cho người dùng Admin.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function messages(): array
    {
        return [
            'shipment_code.unique'       => 'Mã phiếu giao hàng này đã tồn tại.',
            'shipment_type.required'     => 'Vui lòng chọn loại phiếu xuất/giao hàng.',
            'shipping_method.required'   => 'Vui lòng chọn hình thức vận chuyển.',
            'items.required'             => 'Phiếu giao phải có ít nhất 1 dòng sản phẩm.',
            'items.min'                  => 'Phiếu giao phải có ít nhất 1 dòng sản phẩm.',
            'items.*.quantity.required'  => 'Vui lòng nhập số lượng xuất giao.',
            'items.*.quantity.min'       => 'Số lượng xuất giao tối thiểu phải là 1.',
        ];
    }
}
