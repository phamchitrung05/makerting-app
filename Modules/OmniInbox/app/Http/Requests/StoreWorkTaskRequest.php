<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate tạo công việc phát sinh trong hội thoại (`ConversationChecklistController::addWorkTask`).
 * =====================================================================
 */
class StoreWorkTaskRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:240'],
        ];
    }
}
