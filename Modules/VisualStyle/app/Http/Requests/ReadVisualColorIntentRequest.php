<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra câu cần đọc màu trước khi gọi dịch vụ.
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): dùng quyền đã kiểm tra trên route.
 * - rules(): giới hạn nội dung đầu vào.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Văn bản khách gửi.
 * - OUTPUT: Chuỗi hợp lệ hoặc lỗi 422.
 * =====================================================================
 */
final class ReadVisualColorIntentRequest extends FormRequest
{
    /** CHỨC NĂNG: Dùng middleware phân quyền. INPUT: Không. OUTPUT: Cho qua. */
    public function authorize(): bool
    {
        return true;
    }

    /** CHỨC NĂNG: Giới hạn kích thước câu. INPUT: Không. OUTPUT: Quy tắc cho text. */
    public function rules(): array
    {
        return ['text' => ['required', 'string', 'max:5000']];
    }
}
