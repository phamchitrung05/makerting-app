<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate lưu ảnh khách gửi vào thư viện Media (`ConversationMediaController::saveInboundMedia`).
 * =====================================================================
 */
class SaveInboundMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'message_id' => ['required', 'integer'],
            'url'        => ['required', 'url', 'max:2000'],
        ];
    }
}
