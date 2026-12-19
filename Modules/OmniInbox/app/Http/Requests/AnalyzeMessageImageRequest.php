<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra đầu vào cho API yêu cầu AI Vision
 * đọc thủ công 1 ảnh đính kèm trong tin nhắn OmniInbox.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép người dùng đã đăng nhập admin (kiểm tra quyền ở middleware/policy).
 * - rules(): xác thực `attachment_index` (số nguyên >= 0) và cờ `force` (boolean tùy chọn).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP POST payload `{ attachment_index: int, force?: bool }`.
 * - OUTPUT: Mảng dữ liệu đã validate cho `ConversationMessageController::analyzeImage()`.
 * =====================================================================
 */
class AnalyzeMessageImageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'attachment_index' => ['required', 'integer', 'min:0'],
            'force'            => ['sometimes', 'boolean'],
        ];
    }
}
