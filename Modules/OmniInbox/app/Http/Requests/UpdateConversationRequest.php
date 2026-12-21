<?php

namespace Modules\OmniInbox\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate dữ liệu cập nhật hội thoại & CRM
 * khách hàng (`ConversationController::update`).
 * =====================================================================
 *
 * Chặn enum không hợp lệ (`status`, `ai_mode`, `outcome`), kiểm tra khóa ngoại
 * `assigned_user_id`, thông tin `contact.*` và `tag_ids` / `new_tags`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - authorize(): cho phép request đã qua `auth:sanctum`.
 * - rules(): quy tắc validation cho metadata hội thoại, CRM và tags.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP PATCH payload cập nhật hội thoại.
 * - OUTPUT: bool authorize và mảng validation rules.
 * =====================================================================
 */
class UpdateConversationRequest extends FormRequest
{
    /**
     * CHỨC NĂNG: Xác nhận quyền cập nhật hội thoại.
     * INPUT: không. OUTPUT: bool (true).
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Trả về bộ quy tắc kiểm tra trường cập nhật hội thoại và CRM khách.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status'                => ['sometimes', 'string', Rule::in(ConversationStatus::values())],
            'ai_mode'               => ['sometimes', 'string', Rule::in(ConversationAiMode::values())],
            'outcome'               => ['sometimes', 'string', Rule::in(ConversationOutcome::values())],
            'assigned_user_id'      => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'needs_human_attention'       => ['sometimes', 'boolean'],
            'is_training'                 => ['sometimes', 'boolean'],
            'is_executive_room'           => ['sometimes', 'boolean'],
            'executive_require_mention'   => ['sometimes', 'boolean'],
            'auto_approve_owner_training' => ['sometimes', 'boolean'],
            'resume_ai'                   => ['sometimes', 'boolean'],
            'writing_profile_id'    => ['sometimes', 'nullable', 'integer'],
            'visual_style_id'       => ['sometimes', 'nullable', 'integer'],
            'mark_read'             => ['sometimes', 'boolean'],
            'contact'               => ['sometimes', 'array'],
            'contact.display_name'  => ['sometimes', 'nullable', 'string', 'max:160'],
            'contact.brand_name'    => ['sometimes', 'nullable', 'string', 'max:191'],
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
