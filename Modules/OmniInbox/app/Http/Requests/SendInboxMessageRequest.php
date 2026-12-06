<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest kiểm tra dữ liệu gửi tin nhắn thủ công từ
 * nhân viên trong Live Chat (`ConversationController::sendMessage`).
 * =====================================================================
 *
 * Bảo đảm tin nhắn phải có ít nhất nội dung văn bản (`content`), `media_asset_id`
 * hoặc `image_url`, kèm tag Meta Messenger tùy chọn khi gửi ngoài cửa sổ 24h.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua middleware `auth:sanctum`.
 * - rules(): quy tắc validation cho `content`, `media_asset_id`, `image_url`, `tag`.
 * - messages(): thông báo lỗi tiếng Việt thân thiện cho UI.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP POST body từ UI Live Chat.
 * - OUTPUT: bool authorize và mảng validation rules/messages.
 * =====================================================================
 */
class SendInboxMessageRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Xác nhận quyền gửi request (đã kiểm tra qua Sanctum middleware).
     * INPUT: không. OUTPUT: bool (true).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả về bộ quy tắc kiểm tra dữ liệu tin nhắn gửi đi.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'content'        => ['required_without_all:media_asset_id,image_url', 'nullable', 'string', 'max:4000'],
            'media_asset_id' => ['nullable', 'integer', 'exists:media_assets,id'],
            'image_url'      => ['nullable', 'url', 'max:1000'],
            'tag'            => ['nullable', 'string', 'max:64'],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về thông báo lỗi tiếng Việt tùy biến cho UI.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content.required_without_all' => 'Vui lòng nhập nội dung tin nhắn hoặc chọn hình ảnh đính kèm.',
        ];
    }
}
