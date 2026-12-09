<?php

namespace Modules\Customer\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu đầu vào khi tạo mới khách hàng.
 * =====================================================================
 *
 * Kiểm tra các cột hợp lệ của bảng `customers`: `name` (bắt buộc, tối đa
 * 191 ký tự), `phone` (tối đa 30 ký tự, cho phép dấu chấm/khoảng trắng
 * hoặc chuỗi số mẫu), `address`, `note`, `is_active` và `last_order`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép khi user đã đăng nhập.
 * - rules(): quy tắc validate các trường khách hàng.
 * - messages(): thông báo lỗi tiếng Việt thân thiện.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP POST payload tạo khách hàng.
 * - OUTPUT: Mảng dữ liệu đã validate qua `$request->validated()`.
 * =====================================================================
 */
class StoreCustomerRequest extends FormRequest
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra quyền gửi request (ủy quyền chi tiết ở middleware).
     * =====================================================================
     *
     * INPUT: không. OUTPUT: bool. SIDE EFFECT: không.
     * =====================================================================
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo rule validate tạo mới khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     * =====================================================================
     */
    public function rules(): array
    {
        return [
            'name'       => ['required', 'string', 'max:191'],
            'phone'      => ['nullable', 'string', 'max:30'],
            'address'    => ['nullable', 'string', 'max:5000'],
            'note'       => ['nullable', 'string', 'max:10000'],
            'is_active'  => ['sometimes', 'boolean'],
            'last_order' => ['nullable', 'date'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt cho form tạo khách hàng.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     * =====================================================================
     */
    public function messages(): array
    {
        return [
            'name.required'     => 'Vui lòng nhập tên khách hàng.',
            'name.max'          => 'Tên khách hàng không được vượt quá 191 ký tự.',
            'phone.max'         => 'Số điện thoại không được vượt quá 30 ký tự.',
            'address.max'       => 'Địa chỉ không được vượt quá 5000 ký tự.',
            'note.max'          => 'Ghi chú không được vượt quá 10000 ký tự.',
            'is_active.boolean' => 'Trạng thái hoạt động không hợp lệ.',
            'last_order.date'   => 'Thời gian đơn hàng gần nhất không đúng định dạng ngày giờ.',
        ];
    }
}
