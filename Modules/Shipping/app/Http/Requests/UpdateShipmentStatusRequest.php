<?php

namespace Modules\Shipping\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Shipping\Enums\ShipmentStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest chuyển nhanh trạng thái phiếu giao hàng.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `{ status, note?, carrier_name?, tracking_code? }`.
 * - OUTPUT: Dữ liệu hợp lệ để `ShippingService::updateStatus()` xử lý trừ/hoàn kho.
 * =====================================================================
 */
class UpdateShipmentStatusRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate cho trạng thái đích và thông tin vận đơn đi kèm.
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
            'status'        => ['required', Rule::in(array_column(ShipmentStatus::cases(), 'value'))],
            'note'          => ['nullable', 'string', 'max:500'],
            'carrier_name'  => ['nullable', 'string', 'max:120'],
            'tracking_code' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt khi chuyển trạng thái phiếu giao.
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
            'status.required' => 'Vui lòng chọn trạng thái mới cho phiếu giao.',
        ];
    }
}
