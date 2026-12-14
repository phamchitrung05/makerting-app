<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu duyệt gửi bản nháp AI (`AiAssistController::approveDraft`).
 * =====================================================================
 */
class ApproveAiDraftRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'content' => ['nullable', 'string', 'max:4000'],
        ];
    }
}
