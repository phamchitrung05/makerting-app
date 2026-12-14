<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật mẫu Q&A (`QaExampleController::update`).
 * =====================================================================
 */
class UpdateQaExampleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'customer_question' => ['sometimes', 'required', 'string', 'max:2000'],
            'staff_answer'      => ['sometimes', 'required', 'string', 'max:4000'],
            'category'          => ['nullable', 'string', 'max:80'],
            'tags'              => ['nullable', 'array', 'max:10'],
            'tags.*'            => ['string', 'max:60'],
            'is_approved'       => ['sometimes', 'boolean'],
        ];
    }
}
