<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;

class StoreInboxChannelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'name'                             => ['required', 'string', 'max:160'],
            'code'                             => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', 'unique:inbox_channels,code'],
            'platform'                         => ['required', 'string', Rule::in(InboxPlatform::values())],
            'auth_type'                        => ['nullable', 'string', Rule::in(ChannelAuthType::values())],
            'channel_group_id'                 => ['nullable', 'integer', 'exists:channel_groups,id'],
            'external_channel_id'              => ['nullable', 'string', 'max:120'],
            'default_ai_mode'                  => ['nullable', 'string', Rule::in(ConversationAiMode::values())],
            'default_writing_profile_id'       => ['nullable', 'integer'],
            'default_visual_style_id'          => ['nullable', 'integer'],
            'status'                           => ['nullable', 'string', Rule::in(ChannelStatus::values())],
            'settings_json'                    => ['nullable', 'array'],
            'credentials'                      => ['nullable', 'array'],
            'credentials.page_access_token'    => ['nullable', 'string', 'max:2000'],
            'credentials.access_token'         => ['nullable', 'string', 'max:2000'],
            'credentials.refresh_token'        => ['nullable', 'string', 'max:2000'],
            'credentials.app_secret'           => ['nullable', 'string', 'max:500'],
            'credentials.verify_token'         => ['nullable', 'string', 'max:255'],
            'credentials.oa_secret_key'        => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập tên kênh kết nối.',
            'code.regex'    => 'Mã kênh chỉ được chứa chữ thường, số, dấu gạch ngang hoặc gạch dưới.',
            'code.unique'   => 'Mã kênh này đã tồn tại.',
            'platform.in'   => 'Nền tảng kết nối không hợp lệ.',
        ];
    }
}
