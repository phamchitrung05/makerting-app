<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Rules\ValidSkillDependenciesRule;
use Modules\AiAgentStudio\Rules\ValidSkillFilesRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới AI Agent Skill trong Studio.
 * =====================================================================
 */
class StoreAiAgentSkillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu tạo mới Skill.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'code' => [
                'required',
                'string',
                'max:100',
                'regex:/^[a-z0-9][a-z0-9._-]*$/',
                Rule::unique('ai_agent_skills', 'code'),
            ],
            'name' => ['required', 'string', 'max:160'],
            'module_scope' => ['nullable', 'string', Rule::in(AiAgent::MODULE_SCOPES)],
            'description' => ['required', 'string', 'max:2000'],
            'instructions' => ['required', 'string', 'max:100000'],
            'files_json' => ['nullable', 'array', new ValidSkillFilesRule],
            'files_json.*' => ['string'],
            'dependencies_json' => ['nullable', 'array', new ValidSkillDependenciesRule],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
