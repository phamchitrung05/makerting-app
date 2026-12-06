<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;

class UpdateInboxChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name'                             => ['sometimes', 'required', 'string', 'max:160'],
            'auth_type'                        => ['sometimes', 'string', Rule::in(ChannelAuthType::values())],
            'channel_group_id'                 => ['sometimes', 'nullable', 'integer', 'exists:channel_groups,id'],
            'external_channel_id'              => ['sometimes', 'nullable', 'string', 'max:120'],
            'default_ai_mode'                  => ['sometimes', 'string', Rule::in(ConversationAiMode::values())],
            'default_writing_profile_id'       => ['sometimes', 'nullable', 'integer'],
            'default_visual_style_id'          => ['sometimes', 'nullable', 'integer'],
            'status'                           => ['sometimes', 'string', Rule::in(ChannelStatus::values())],
            'settings_json'                    => ['sometimes', 'nullable', 'array'],
            'credentials'                      => ['sometimes', 'nullable', 'array'],
            'credentials.page_access_token'    => ['nullable', 'string', 'max:2000'],
            'credentials.access_token'         => ['nullable', 'string', 'max:2000'],
            'credentials.refresh_token'        => ['nullable', 'string', 'max:2000'],
            'credentials.app_secret'           => ['nullable', 'string', 'max:500'],
            'credentials.verify_token'         => ['nullable', 'string', 'max:255'],
            'credentials.oa_secret_key'        => ['nullable', 'string', 'max:500'],
        ];
    }
}
