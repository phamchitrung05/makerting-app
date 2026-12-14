<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate gắn MediaAsset vào hội thoại (`ConversationMediaController::attachMedia`).
 * =====================================================================
 */
class AttachConversationMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'media_asset_id' => ['required', 'integer', 'exists:media_assets,id'],
            'slot'           => ['nullable', 'string', 'in:ai_design,sent,customer'],
        ];
    }
}
