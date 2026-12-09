<?php

namespace Modules\Customer\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\Customer\Enums\CustomerNoteType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu thêm nhật ký chăm sóc khách hàng.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép đi qua sau middleware kiểm tra quyền route.
 * - rules(): luật validate loại ghi chú, nội dung và cờ ghim.
 * - messages(): thông báo lỗi tiếng Việt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP payload `POST /api/v1/admin/customer/customers/{customer}/notes`.
 * - OUTPUT: mảng dữ liệu hợp lệ hoặc `422 ValidationException`.
 * =====================================================================
 */
class StoreCustomerNoteRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Cho phép request đi tiếp sau khi middleware route xác thực quyền.
     * INPUT: không. OUTPUT: bool.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Luật validate cho bản ghi nhật ký chăm sóc mới.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'type'      => ['nullable', 'string', Rule::in(CustomerNoteType::values())],
            'content'   => ['required', 'string', 'max:5000'],
            'is_pinned' => ['nullable', 'boolean'],
        ];
    }

    /**
     * CHỨC NĂNG: Thông báo lỗi tiếng Việt khi tạo ghi chú chăm sóc.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    public function messages(): array
    {
        return [
            'content.required' => 'Vui lòng nhập nội dung ghi chú chăm sóc.',
            'type.in'          => 'Loại nhật ký chăm sóc không hợp lệ.',
        ];
    }
}
