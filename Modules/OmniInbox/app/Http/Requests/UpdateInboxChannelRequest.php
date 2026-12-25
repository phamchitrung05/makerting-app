<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu cập nhật cấu hình kênh kết nối
 * (`InboxChannelController::update`).
 * =====================================================================
 *
 * Cho phép cập nhật từng phần (`sometimes`) tên kênh, nhóm kênh, AI mode,
 * cấu hình `settings_json` và bổ sung/thay mới `credentials.*`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua `auth:sanctum`.
 * - rules(): quy tắc validate từng trường cấu hình kênh và credentials.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP PUT/PATCH payload cập nhật kênh.
 * - OUTPUT: bool authorize và mảng validation rules.
 * =====================================================================
 */
class UpdateInboxChannelRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Xác nhận quyền cập nhật kênh kết nối.
     * INPUT: không. OUTPUT: bool (true).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả về bộ quy tắc validate cập nhật từng phần cấu hình kênh.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $channel = $this->route('channel');
        $channelId = $channel instanceof InboxChannel ? $channel->id : (is_numeric($channel) ? (int) $channel : null);
        $platform = $channel instanceof InboxChannel ? (string) $channel->platform : (string) $this->input('platform', '');

        return [
            'name'                             => ['sometimes', 'required', 'string', 'max:160'],
            'auth_type'                        => ['sometimes', 'string', Rule::in(ChannelAuthType::values())],
            'oauth_client_app_id'              => ['sometimes', 'nullable', 'integer', 'exists:oauth_client_apps,id'],
            'channel_group_id'                 => ['sometimes', 'nullable', 'integer', 'exists:channel_groups,id'],
            'external_channel_id'              => [
                'sometimes',
                'nullable',
                'string',
                'max:120',
                Rule::unique('inbox_channels', 'external_channel_id')
                    ->where('platform', $platform)
                    ->whereNull('deleted_at')
                    ->ignore($channelId),
            ],
            'default_ai_mode'                  => ['sometimes', 'string', Rule::in(ConversationAiMode::values())],
            'default_writing_profile_id'       => ['sometimes', 'nullable', 'integer'],
            'default_visual_style_id'          => ['sometimes', 'nullable', 'integer'],
            'status'                           => ['sometimes', 'string', Rule::in(ChannelStatus::values())],
            'settings_json'                           => ['sometimes', 'nullable', 'array'],
            'settings_json.*'                         => ['nullable'],
            'settings_json.debounce_seconds'          => ['nullable', 'integer', 'min:1', 'max:30'],
            'settings_json.human_pause_minutes'       => ['nullable', 'integer', 'min:1', 'max:1440'],
            'settings_json.ai_persona_name'           => ['nullable', 'string', 'max:60'],
            'settings_json.ai_agent_preset_key'       => [
                'nullable',
                'string',
                'max:100',
                static fn (string $attribute, mixed $value, \Closure $fail) => app(OmniInboxConfigService::class)->validateChannelAgentPresetCode($value, $fail),
            ],
            'settings_json.ai_workflow_id'            => [
                'nullable',
                'integer',
                'min:1',
                static fn (string $attribute, mixed $value, \Closure $fail) => app(OmniInboxConfigService::class)->validateChannelWorkflowId($value, $fail),
            ],
            'settings_json.ai_workflow_mode'          => ['nullable', 'string', Rule::in(['live', 'shadow'])],
            'settings_json.is_executive_channel'      => ['nullable', 'boolean'],
            'settings_json.executive_admin_user_id'   => ['nullable', 'integer', 'exists:users,id'],
            'settings_json.owner_zalo_uids'           => ['nullable', 'array'],
            'settings_json.owner_zalo_uids.*'         => ['string', 'max:64'],
            'credentials'                      => ['sometimes', 'nullable', 'array'],
            'credentials.page_access_token'    => ['nullable', 'string', 'max:2000'],
            'credentials.access_token'         => ['nullable', 'string', 'max:2000'],
            'credentials.refresh_token'        => ['nullable', 'string', 'max:2000'],
            'credentials.app_id'               => ['nullable', 'string', 'max:120'],
            'credentials.app_secret'           => ['nullable', 'string', 'max:500'],
            'credentials.verify_token'         => ['nullable', 'string', 'max:255'],
            'credentials.oa_secret_key'        => ['nullable', 'string', 'max:500'],
            'credentials.bridge_secret'        => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * CHỨC NĂNG: Trả về thông báo lỗi tiếng Việt khi cập nhật kênh thất bại.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'external_channel_id.unique'        => 'ID kênh (Page ID / OA ID) này đã được kết nối trên một kênh khác.',
            'settings_json.ai_persona_name.max'     => 'Tên xưng hô Trợ lý AI không được vượt quá 60 ký tự.',
            'settings_json.ai_agent_preset_key.max' => 'Mã AI Agent phụ trách kênh không được vượt quá 100 ký tự.',
        ];
    }
}
