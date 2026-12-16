<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra dữ liệu khi tạo giao dịch thanh toán / hoàn tiền.
 * =====================================================================
 *
 * Ràng buộc `order_id` tồn tại, `amount > 0`, loại giao dịch (`payment` | `refund`),
 * phương thức, trạng thái đối soát, mã tham chiếu và mảng ID bill `receipt_media_ids`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : JSON payload từ `PaymentCreateDialog` hoặc màn hình `Payment`.
 * - OUTPUT: Mảng dữ liệu hợp lệ hoặc lỗi HTTP 422.
 * =====================================================================
 */
class StorePaymentRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate tạo giao dịch thanh toán / hoàn tiền.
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
            'payment_code'        => ['nullable', 'string', 'max:50', 'unique:payments,payment_code'],
            'order_id'            => ['required', 'integer', 'exists:orders,id'],
            'customer_id'         => ['nullable', 'integer', 'exists:customers,id'],
            'shipment_id'         => ['nullable', 'integer', 'min:1'],
            'transaction_type'    => ['required', Rule::in(array_column(PaymentTransactionType::cases(), 'value'))],
            'method'              => ['required', Rule::in(array_column(PaymentMethod::cases(), 'value'))],
            'amount'              => ['required', 'numeric', 'gt:0'],
            'status'              => ['nullable', Rule::in(array_column(PaymentStatus::cases(), 'value'))],
            'reference_code'      => ['nullable', 'string', 'max:120'],
            'paid_at'             => ['nullable', 'date'],
            'note'                => ['nullable', 'string', 'max:2000'],
            'receipt_media_ids'   => ['nullable', 'array'],
            'receipt_media_ids.*' => ['integer', 'min:1'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt rõ ràng khi tạo giao dịch.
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
            'payment_code.unique'       => 'Mã giao dịch thanh toán này đã tồn tại.',
            'order_id.required'         => 'Vui lòng chọn đơn hàng cần ghi nhận thanh toán.',
            'order_id.exists'           => 'Đơn hàng được chọn không tồn tại.',
            'transaction_type.required' => 'Vui lòng chọn loại giao dịch (Thu tiền / Hoàn tiền).',
            'method.required'           => 'Vui lòng chọn phương thức thanh toán.',
            'amount.required'           => 'Vui lòng nhập số tiền.',
            'amount.gt'                 => 'Số tiền giao dịch phải lớn hơn 0.',
        ];
    }
}
