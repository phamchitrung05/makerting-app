<?php

namespace Modules\AiWorkflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\AiWorkflow\Rules\ValidWorkflowGraphRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới quy trình `AiWorkflow`.
 * =====================================================================
 */
class StoreAiWorkflowRequest extends FormRequest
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
            'code'                  => ['nullable', 'string', 'max:80'],
            'name'                  => ['required', 'string', 'max:191'],
            'description'           => ['nullable', 'string', 'max:2000'],
            'module_scope'          => ['nullable', 'string', 'max:50'],
            'trigger_type'          => ['nullable', 'string', 'max:50'],
            'trigger_config_json'   => ['nullable', 'array'],
            'graph_json'            => ['nullable', 'array', new ValidWorkflowGraphRule(strict: false)],
            'variables_schema_json' => ['nullable', 'array'],
            'settings_json'         => ['nullable', 'array'],
            'is_active'             => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Vui lòng nhập tên quy trình Workflow.',
            'name.max'      => 'Tên quy trình không vượt quá 191 ký tự.',
        ];
    }
}
