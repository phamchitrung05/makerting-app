<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu chạy thử / thực thi AI Agent qua API.
 * =====================================================================
 * Hỗ trợ chế độ `sync` (trả kết quả ngay 200) và `async` (đẩy hàng đợi
 * `ai-agent` qua TaskCenter trả 202 Accepted).
 * =====================================================================
 */
class RunAiAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu đầu vào chạy Agent.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:32000'],
            'mode' => ['nullable', 'string', Rule::in(['sync', 'async'])],
            'conversation_id' => ['nullable', 'string', 'max:36'],
            'channel_group_id' => ['nullable', 'integer'],
            'variables' => ['nullable', 'array'],
            'override_provider_key' => ['nullable', 'string', 'max:60'],
            'override_model_id' => ['nullable', 'string', 'max:191'],
            'timeout' => ['nullable', 'integer', 'min:5', 'max:300'],
            'dedupe_key' => ['nullable', 'string', 'max:191'],
        ];
    }
}
