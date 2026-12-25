<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu tạo mới kênh kết nối
 * (`InboxChannelController::store`).
 * =====================================================================
 *
 * Kiểm tra tên kênh, mã kênh URL-safe duy nhất, enum nền tảng/xác thực/AI mode/
 * trạng thái và tập khóa credentials bí mật của nền tảng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua `auth:sanctum`.
 * - rules(): quy tắc validate thông tin kênh và `credentials.*`.
 * - messages(): thông báo lỗi tiếng Việt cho form Kết nối nền tảng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP POST payload tạo kênh kết nối.
 * - OUTPUT: bool authorize và mảng validation rules/messages.
 * =====================================================================
 */
class StoreInboxChannelRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Xác nhận quyền tạo kênh (phân quyền qua middleware route).
     * INPUT: không. OUTPUT: bool (true).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả về bộ quy tắc validate thông tin kênh và credentials.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name'                             => ['required', 'string', 'max:160'],
            'code'                             => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9]+(?:[-_][a-z0-9]+)*$/', 'unique:inbox_channels,code'],
            'platform'                         => ['required', 'string', Rule::in(InboxPlatform::values())],
            'auth_type'                        => ['nullable', 'string', Rule::in(ChannelAuthType::values())],
            'oauth_client_app_id'              => ['nullable', 'integer', 'exists:oauth_client_apps,id'],
            'channel_group_id'                 => ['nullable', 'integer', 'exists:channel_groups,id'],
            'external_channel_id'              => [
                'nullable',
                'string',
                'max:120',
                Rule::unique('inbox_channels', 'external_channel_id')
                    ->where('platform', (string) $this->input('platform', ''))
                    ->whereNull('deleted_at'),
            ],
            'default_ai_mode'                  => ['nullable', 'string', Rule::in(ConversationAiMode::values())],
            'default_writing_profile_id'       => ['nullable', 'integer'],
            'default_visual_style_id'          => ['nullable', 'integer'],
            'status'                           => ['nullable', 'string', Rule::in(ChannelStatus::values())],
            'settings_json'                           => ['nullable', 'array'],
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
            'credentials'                      => ['nullable', 'array'],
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
     * CHỨC NĂNG: Trả về thông báo lỗi tiếng Việt khi tạo kênh thất bại.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required'              => 'Vui lòng nhập tên kênh kết nối.',
            'code.regex'                 => 'Mã kênh chỉ được chứa chữ thường, số, dấu gạch ngang hoặc gạch dưới.',
            'code.unique'                => 'Mã kênh này đã tồn tại.',
            'external_channel_id.unique'     => 'ID kênh (Page ID / OA ID) này đã được kết nối trên một kênh khác.',
            'platform.in'                    => 'Nền tảng kết nối không hợp lệ.',
            'settings_json.ai_persona_name.max'     => 'Tên xưng hô Trợ lý AI không được vượt quá 60 ký tự.',
            'settings_json.ai_agent_preset_key.max' => 'Mã AI Agent phụ trách kênh không được vượt quá 100 ký tự.',
        ];
    }
}
