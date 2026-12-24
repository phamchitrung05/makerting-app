<?php

namespace Modules\AiWorkflow\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Modules\AiWorkflow\Rules\ValidWorkflowGraphRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật bản nháp quy trình `AiWorkflow`.
 * =====================================================================
 */
class UpdateAiWorkflowRequest extends FormRequest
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
            'name'                  => ['sometimes', 'required', 'string', 'max:191'],
            'description'           => ['sometimes', 'nullable', 'string', 'max:2000'],
            'module_scope'          => ['sometimes', 'nullable', 'string', 'max:50'],
            'trigger_type'          => ['sometimes', 'nullable', 'string', 'max:50'],
            'trigger_config_json'   => ['sometimes', 'nullable', 'array'],
            'graph_json'            => ['sometimes', 'nullable', 'array', new ValidWorkflowGraphRule(strict: false)],
            'variables_schema_json' => ['sometimes', 'nullable', 'array'],
            'settings_json'         => ['sometimes', 'nullable', 'array'],
            'is_active'             => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Tên quy trình không được để trống.',
        ];
    }
}
