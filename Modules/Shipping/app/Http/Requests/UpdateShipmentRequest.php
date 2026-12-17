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
 * CHỨC NĂNG FILE: FormRequest kiểm tra dữ liệu khi cập nhật phiếu giao hàng.
 * =====================================================================
 *
 * Hỗ trợ cập nhật thông tin vận đơn, cước phí, người nhận, ghi chú, ảnh chứng từ,
 * trạng thái và danh sách hàng (nếu phiếu chưa trừ kho ký gửi).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON payload từ `PUT/PATCH /shipments/{shipment}`.
 * - OUTPUT: Mảng dữ liệu hợp lệ để `ShippingService::update()` xử lý.
 * =====================================================================
 */
class UpdateShipmentRequest extends FormRequest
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
     * CHỨC NĂNG: Khai báo luật validate cập nhật phiếu giao hàng.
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
            'shipment_type'       => ['sometimes', Rule::in(array_column(ShipmentType::cases(), 'value'))],
            'customer_id'          => ['nullable', 'integer', 'exists:customers,id'],
            'order_id'             => ['nullable', 'integer', 'exists:orders,id'],
            'shipping_method'      => [
                'sometimes',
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
            'shipping_method_id'   => ['sometimes', 'nullable', 'integer', 'exists:shipping_methods,id'],
            'shipping_driver_id'   => ['sometimes', 'nullable', 'integer', 'exists:shipping_drivers,id'],
            'driver_name'          => ['sometimes', 'nullable', 'string', 'max:150'],
            'driver_phone'         => ['sometimes', 'nullable', 'string', 'max:50'],
            'driver_vehicle_plate' => ['sometimes', 'nullable', 'string', 'max:40'],
            'carrier_name'         => ['nullable', 'string', 'max:120'],
            'tracking_code'       => ['nullable', 'string', 'max:120'],
            'recipient_name'      => ['nullable', 'string', 'max:150'],
            'recipient_phone'     => ['nullable', 'string', 'max:50'],
            'shipping_address'    => ['nullable', 'string', 'max:1000'],
            'shipping_fee'        => ['nullable', 'numeric', 'min:0'],
            'status'              => ['sometimes', Rule::in(array_column(ShipmentStatus::cases(), 'value'))],
            'expected_at'         => ['nullable', 'date'],
            'note'                => ['nullable', 'string', 'max:2000'],
            'proof_media_ids'     => ['sometimes', 'array'],
            'proof_media_ids.*'   => ['integer', 'min:1'],
            'items'               => ['sometimes', 'array', 'min:1'],
            'items.*.customer_stock_id' => ['nullable', 'integer', 'exists:customer_stocks,id'],
            'items.*.order_id'          => ['nullable', 'integer', 'exists:orders,id'],
            'items.*.order_item_id'     => ['nullable', 'integer', 'exists:order_items,id'],
            'items.*.product_name'      => ['nullable', 'string', 'max:255'],
            'items.*.variant_name'      => ['nullable', 'string', 'max:255'],
            'items.*.sku'               => ['nullable', 'string', 'max:120'],
            'items.*.unit'              => ['nullable', 'string', 'max:50'],
            'items.*.quantity'          => ['required_with:items', 'integer', 'min:1'],
            'items.*.note'              => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt khi cập nhật phiếu giao.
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
            'items.min'                 => 'Phiếu giao phải giữ ít nhất 1 dòng sản phẩm.',
            'items.*.quantity.min'      => 'Số lượng xuất giao tối thiểu phải là 1.',
        ];
    }
}
