<?php

namespace Modules\CustomerStock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu khi cập nhật ghi chú lô hàng ký gửi.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize() / rules() / messages().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP PATCH payload (`note`).
 * - OUTPUT: Dữ liệu hợp lệ cho `CustomerStockController::updateNote()`.
 * =====================================================================
 */
class UpdateCustomerStockNoteRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cho phép request đi qua FormRequest.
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
     * CHỨC NĂNG: Khai báo rules cập nhật ghi chú bảo quản / kệ kho.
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
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
