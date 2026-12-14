<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu đánh dấu đã xem hội thoại (`ConversationController::markSeen`).
 * =====================================================================
 */
class MarkConversationSeenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'up_to_message_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
