<?php

namespace Modules\AiWorkflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu chạy thử Sandbox trên Canvas
 * (`POST /api/v1/admin/ai-workflow/workflows/{workflow}/simulate`).
 * CÁC HÀM/METHOD TRONG FILE: authorize(), rules(), messages().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): request Sandbox → dữ liệu hợp lệ hoặc lỗi validation.
 * =====================================================================
 */
class SimulateAiWorkflowRequest extends FormRequest
{
    /** INPUT: Request đã qua middleware quyền. OUTPUT: Cho phép kiểm định dữ liệu. */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * INPUT: Không có. OUTPUT: Quy tắc Sandbox, gồm tùy chọn tôn trọng Entry Guard.
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message'         => ['nullable', 'string', 'max:4000'],
            'run_id'          => ['nullable', 'integer', 'min:1'],
            'use_draft_graph' => ['nullable', 'boolean'],
            'respect_entry_guard' => ['nullable', 'boolean'],
            'initial_slots'   => ['nullable', 'array'],
            'contact'         => ['nullable', 'array'],
            'contact.name'          => ['nullable', 'string', 'max:191'],
            'contact.phone'         => ['nullable', 'string', 'max:50'],
            'trigger_type'          => ['nullable', 'string', 'max:50'],
            'simulate_agent_code'   => ['nullable', 'string', 'max:100'],
            'simulate_persona_name' => ['nullable', 'string', 'max:60'],
        ];
    }

    /**
     * INPUT: Không có. OUTPUT: Thông báo lỗi tiếng Việt.
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'message.max' => 'Tin nhắn giả lập không được vượt quá 4000 ký tự.',
        ];
    }
}
