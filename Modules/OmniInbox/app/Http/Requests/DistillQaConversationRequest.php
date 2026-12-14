<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu lọc bài học thủ công (`QaExampleController::distillConversation`).
 * =====================================================================
 */
class DistillQaConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'only_new' => ['sometimes', 'boolean'],
        ];
    }
}
