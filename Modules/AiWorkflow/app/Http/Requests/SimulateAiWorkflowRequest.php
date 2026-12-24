<?php

namespace Modules\AiWorkflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu chạy thử Sandbox trên Canvas
 * (`POST /api/v1/admin/ai-workflow/workflows/{workflow}/simulate`).
 * =====================================================================
 */
class SimulateAiWorkflowRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'message'         => ['nullable', 'string', 'max:4000'],
            'run_id'          => ['nullable', 'integer', 'min:1'],
            'use_draft_graph' => ['nullable', 'boolean'],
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
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'message.max' => 'Tin nhắn giả lập không được vượt quá 4000 ký tự.',
        ];
    }
}
