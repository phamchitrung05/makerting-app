<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra dữ liệu khi cập nhật giao dịch thanh toán.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON payload từ `PUT/PATCH /payments/{payment}`.
 * - OUTPUT: Dữ liệu hợp lệ để `PaymentService::update()` xử lý & đồng bộ `Order`.
 * =====================================================================
 */
class UpdatePaymentRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cho phép request đi tiếp (quyền kiểm tại route middleware).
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
     * CHỨC NĂNG: Luật validate cập nhật phiếu thu / hoàn tiền.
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
            'order_id'            => ['sometimes', 'integer', 'exists:orders,id'],
            'customer_id'         => ['nullable', 'integer', 'exists:customers,id'],
            'shipment_id'         => ['nullable', 'integer', 'min:1'],
            'transaction_type'    => ['sometimes', Rule::in(array_column(PaymentTransactionType::cases(), 'value'))],
            'method'              => ['sometimes', Rule::in(array_column(PaymentMethod::cases(), 'value'))],
            'amount'              => ['sometimes', 'numeric', 'gt:0'],
            'status'              => ['sometimes', Rule::in(array_column(PaymentStatus::cases(), 'value'))],
            'reference_code'      => ['nullable', 'string', 'max:120'],
            'paid_at'             => ['nullable', 'date'],
            'note'                => ['nullable', 'string', 'max:2000'],
            'receipt_media_ids'   => ['sometimes', 'array'],
            'receipt_media_ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt khi cập nhật giao dịch.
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
            'amount.gt' => 'Số tiền giao dịch phải lớn hơn 0.',
        ];
    }
}
