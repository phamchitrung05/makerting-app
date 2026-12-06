<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SendInboxMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'content'        => ['required_without_all:media_asset_id,image_url', 'nullable', 'string', 'max:4000'],
            'media_asset_id' => ['nullable', 'integer', 'exists:media_assets,id'],
            'image_url'      => ['nullable', 'url', 'max:1000'],
            'tag'            => ['nullable', 'string', 'max:64'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'content.required_without_all' => 'Vui lòng nhập nội dung tin nhắn hoặc chọn hình ảnh đính kèm.',
        ];
    }
}
