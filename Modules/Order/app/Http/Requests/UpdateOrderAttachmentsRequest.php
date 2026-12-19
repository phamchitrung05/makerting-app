<?php

namespace Modules\Order\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate cập nhật danh sách tệp đính kèm đơn hàng.
 * =====================================================================
 *
 * Dùng cho endpoint `PATCH /api/v1/admin/order/orders/{order}/attachments`,
 * cho phép bổ sung hoặc sắp xếp lại tệp đính kèm kể cả khi đơn hàng đã
 * `Hoàn thành` hoặc `Đã hủy`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): luôn trả `true` (đã qua middleware `permission:order.update`).
 * - rules(): validate `attachment_media_ids` là mảng số nguyên hợp lệ (tối đa 20 tệp).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP PATCH payload `{ attachment_media_ids: int[] }`.
 * - OUTPUT: Mảng rules chuẩn hóa cho `OrderController::updateAttachments()`.
 * =====================================================================
 */
class UpdateOrderAttachmentsRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi qua (middleware route đã kiểm tra `order.update`).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Khai báo luật kiểm tra mảng `attachment_media_ids`.
     *
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'attachment_media_ids'   => ['present', 'nullable', 'array', 'max:20'],
            'attachment_media_ids.*' => ['integer', 'min:1'],
        ];
    }
}
