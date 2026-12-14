<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mẫu Q&A thủ công (`QaExampleController::storeForConversation`).
 * =====================================================================
 */
class StoreQaExampleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer_question' => ['required', 'string', 'max:2000'],
            'staff_answer'      => ['required', 'string', 'max:4000'],
            'category'          => ['nullable', 'string', 'max:80'],
            'tags'              => ['nullable', 'array', 'max:10'],
            'tags.*'            => ['string', 'max:60'],
            'source_message_id' => ['nullable', 'integer', 'min:1'],
            'is_approved'       => ['sometimes', 'boolean'],
        ];
    }
}
