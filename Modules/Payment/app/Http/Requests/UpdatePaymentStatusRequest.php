<?php

namespace Modules\Payment\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Payment\Enums\PaymentStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest chuyển nhanh trạng thái đối soát (`pending`/`confirmed`/`cancelled`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `{ status, note? }`.
 * - OUTPUT: Mảng dữ liệu hợp lệ cho `PaymentController::updateStatus()`.
 * =====================================================================
 */
class UpdatePaymentStatusRequest extends FormRequest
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
     * CHỨC NĂNG: Luật validate trạng thái đối soát đích và ghi chú lý do.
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
            'status' => ['required', Rule::in(array_column(PaymentStatus::cases(), 'value'))],
            'note'   => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt khi chuyển trạng thái đối soát.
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
            'status.required' => 'Vui lòng chọn trạng thái đối soát mới.',
        ];
    }
}
