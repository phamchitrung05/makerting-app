<?php

namespace Modules\VisualStyle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest cập nhật Công tắc Tự chọn Style theo từng
 * Agent (`PUT /agent-policies/{agentCode}` — Task 3.4).
 * =====================================================================
 */
class UpsertVisualStyleAgentPolicyRequest extends FormRequest
{
    /** CHỨC NĂNG: Luôn cho qua vì quyền đã được middleware của route kiểm tra. */
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'agent_label'            => ['nullable', 'string', 'max:160'],
            'auto_select_enabled'    => ['required', 'boolean'],
            'min_top1_score'         => ['nullable', 'numeric', 'min:0.3', 'max:1'],
            'min_score_gap'          => ['nullable', 'numeric', 'min:0', 'max:0.8'],
            'require_zero_conflicts' => ['nullable', 'boolean'],
            'notes'                  => ['nullable', 'string', 'max:1000'],
        ];
    }
}
