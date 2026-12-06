<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;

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
        return [
            'name'                             => ['sometimes', 'required', 'string', 'max:160'],
            'auth_type'                        => ['sometimes', 'string', Rule::in(ChannelAuthType::values())],
            'oauth_client_app_id'              => ['sometimes', 'nullable', 'integer', 'exists:oauth_client_apps,id'],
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
            'credentials.app_id'               => ['nullable', 'string', 'max:120'],
            'credentials.app_secret'           => ['nullable', 'string', 'max:500'],
            'credentials.verify_token'         => ['nullable', 'string', 'max:255'],
            'credentials.oa_secret_key'        => ['nullable', 'string', 'max:500'],
        ];
    }
}
