<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Models\AiAgentSkill;
use Modules\AiAgentStudio\Rules\ValidSkillDependenciesRule;
use Modules\AiAgentStudio\Rules\ValidSkillFilesRule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật AI Agent Skill (partial update).
 * =====================================================================
 */
class UpdateAiAgentSkillRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu cập nhật Skill.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        /** @var AiAgentSkill|null $skill */
        $skill = $this->route('ai_agent_skill');
        $skillId = $skill instanceof AiAgentSkill ? $skill->id : null;

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:100',
                'regex:/^[a-z0-9][a-z0-9._-]*$/',
                Rule::unique('ai_agent_skills', 'code')->ignore($skillId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'module_scope' => ['sometimes', 'required', 'string', Rule::in(AiAgent::MODULE_SCOPES)],
            'description' => ['sometimes', 'required', 'string', 'max:2000'],
            'instructions' => ['sometimes', 'required', 'string', 'max:100000'],
            'files_json' => ['sometimes', 'nullable', 'array', new ValidSkillFilesRule],
            'files_json.*' => ['string'],
            'dependencies_json' => ['sometimes', 'nullable', 'array', new ValidSkillDependenciesRule],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * CHỨC NĂNG: Khóa đổi `code` đối với Skill hệ thống mặc định (`is_system = true`).
     * INPUT: Validator $validator. OUTPUT: void.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            /** @var AiAgentSkill|null $skill */
            $skill = $this->route('ai_agent_skill');
            if ($skill instanceof AiAgentSkill && $skill->is_system && $this->has('code') && (string) $this->input('code') !== $skill->code) {
                $v->errors()->add('code', 'Không được thay đổi mã code của Skill hệ thống.');
            }
        });
    }
}
