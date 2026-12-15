<?php

namespace Modules\CustomerStock\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi kiểm kê điều chỉnh tồn kho ký gửi.
 * =====================================================================
 *
 * Yêu cầu `qty_delta` là số nguyên khác 0 (`not_in:0`) để bù thêm (+) hoặc
 * trừ hao hụt (-), kèm `note` bắt buộc giải trình lý do kiểm kê.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép qua tầng request (đã kiểm middleware permission ở route).
 * - rules() / messages(): quy tắc và thông điệp lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP POST payload (`qty_delta`, `note`).
 * - OUTPUT: Dữ liệu hợp lệ cho `CustomerStockController::adjust()`.
 * =====================================================================
 */
class AdjustCustomerStockRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cho phép request đi qua FormRequest (middleware `customer_stock.manage` kiểm quyền).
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
     * CHỨC NĂNG: Khai báo validation rules cho kiểm kê điều chỉnh tồn kho.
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
            'qty_delta' => ['required', 'integer', 'not_in:0'],
            'note'      => ['required', 'string', 'max:500'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt thân thiện cho FormRequest kiểm kê.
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
            'qty_delta.required' => 'Vui lòng nhập số lượng điều chỉnh.',
            'qty_delta.integer'  => 'Số lượng điều chỉnh phải là số nguyên.',
            'qty_delta.not_in'   => 'Số lượng điều chỉnh phải khác 0.',
            'note.required'      => 'Vui lòng nhập lý do kiểm kê / điều chỉnh tồn kho.',
            'note.max'           => 'Lý do điều chỉnh không vượt quá 500 ký tự.',
        ];
    }
}
