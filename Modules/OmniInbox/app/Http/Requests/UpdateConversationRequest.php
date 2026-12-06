<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;

class UpdateConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'status'                => ['sometimes', 'string', Rule::in(ConversationStatus::values())],
            'ai_mode'               => ['sometimes', 'string', Rule::in(ConversationAiMode::values())],
            'outcome'               => ['sometimes', 'string', Rule::in(ConversationOutcome::values())],
            'assigned_user_id'      => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'needs_human_attention' => ['sometimes', 'boolean'],
            'resume_ai'             => ['sometimes', 'boolean'],
            'writing_profile_id'    => ['sometimes', 'nullable', 'integer'],
            'visual_style_id'       => ['sometimes', 'nullable', 'integer'],
            'mark_read'             => ['sometimes', 'boolean'],
            'contact'               => ['sometimes', 'array'],
            'contact.display_name'  => ['sometimes', 'nullable', 'string', 'max:160'],
            'contact.phone'         => ['sometimes', 'nullable', 'string', 'max:32'],
            'contact.email'         => ['sometimes', 'nullable', 'email', 'max:160'],
            'contact.address'       => ['sometimes', 'nullable', 'string', 'max:500'],
            'contact.notes'         => ['sometimes', 'nullable', 'string', 'max:2000'],
            'tag_ids'               => ['sometimes', 'nullable', 'array'],
            'tag_ids.*'             => ['integer', 'exists:tags,id'],
            'new_tags'              => ['sometimes', 'nullable', 'array'],
            'new_tags.*'            => ['string', 'max:100'],
        ];
    }
}
