<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\WritingStyleProviderContract;
use Modules\CoreAi\Models\AiModel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật AI Agent (partial update).
 * =====================================================================
 *
 * Bảo vệ Agent hệ thống (`is_system = true`): chặn thay đổi trường `code`
 * để các module Tầng 4 gọi theo `code` không bị gãy. Đồng thời kiểm tra
 * khớp `ai_provider_id` ↔ `ai_model_id` sau khi hợp nhất với giá trị cũ.
 * =====================================================================
 */
class UpdateAiAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu cập nhật Agent.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        /** @var AiAgent|null $agent */
        $agent = $this->route('ai_agent');
        $agentId = $agent instanceof AiAgent ? $agent->id : null;
        $maxStepsLimit = max(1, (int) config('aiagentstudio.max_steps_limit', 15));

        return [
            'code' => [
                'sometimes',
                'required',
                'string',
                'max:80',
                'regex:/^[a-z0-9][a-z0-9._-]*$/',
                Rule::unique('ai_agents', 'code')->ignore($agentId),
            ],
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'module_scope' => ['sometimes', 'required', 'string', Rule::in(AiAgent::MODULE_SCOPES)],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'system_prompt' => ['sometimes', 'required', 'string', 'max:50000'],
            'ai_provider_id' => ['sometimes', 'nullable', 'integer', 'exists:ai_providers,id'],
            'ai_model_id' => ['sometimes', 'nullable', 'integer', 'exists:ai_models,id'],
            'writing_profile_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'temperature' => ['sometimes', 'numeric', 'min:0', 'max:2'],
            'max_steps' => ['sometimes', 'integer', 'min:1', 'max:' . $maxStepsLimit],
            'max_tokens' => ['sometimes', 'integer', 'min:64', 'max:128000'],
            'enabled_tools_json' => ['sometimes', 'nullable', 'array'],
            'enabled_tools_json.*' => ['string', 'max:120'],
            'enabled_skills_json' => ['sometimes', 'nullable', 'array'],
            'enabled_skills_json.*' => ['string', 'max:100'],
            'allowed_knowledge_domains_json' => ['sometimes', 'nullable', 'array'],
            'allowed_knowledge_domains_json.*' => ['string', Rule::in(KnowledgeDomain::values())],
            'allowed_query_entities_json' => ['sometimes', 'nullable', 'array'],
            'allowed_query_entities_json.*' => $this->queryEntityItemRules(),
            'output_schema_json' => ['sometimes', 'nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
            'scenarios_enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * CHỨC NĂNG: Chặn đổi `code` của Agent hệ thống & kiểm tra khớp provider/model.
     * INPUT: Validator $validator. OUTPUT: void.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            /** @var AiAgent|null $agent */
            $agent = $this->route('ai_agent');
            if (! $agent instanceof AiAgent) {
                return;
            }

            if ($agent->is_system && $this->has('code') && (string) $this->input('code') !== $agent->code) {
                $v->errors()->add('code', 'Không được thay đổi mã code của Agent hệ thống.');
            }

            $providerId = $this->has('ai_provider_id') ? $this->input('ai_provider_id') : $agent->ai_provider_id;
            $modelId = $this->has('ai_model_id') ? $this->input('ai_model_id') : $agent->ai_model_id;

            if ($providerId !== null && $modelId !== null) {
                $belongs = AiModel::query()
                    ->whereKey((int) $modelId)
                    ->where('ai_provider_id', (int) $providerId)
                    ->exists();

                if (! $belongs) {
                    $v->errors()->add('ai_model_id', 'Model đã chọn không thuộc nhà cung cấp AI tương ứng.');
                }
            }

            if ($this->has('writing_profile_id')) {
                $writingProfileId = $this->input('writing_profile_id');
                if ($writingProfileId !== null && app()->bound(WritingStyleProviderContract::class)) {
                    if (! app(WritingStyleProviderContract::class)->profileExistsAndUsable((int) $writingProfileId)) {
                        $v->errors()->add('writing_profile_id', 'Hồ sơ Văn phong đã chọn không tồn tại hoặc chưa ở trạng thái khả dụng.');
                    }
                }
            }
        });
    }

    /**
     * @return list<mixed>
     */
    protected function queryEntityItemRules(): array
    {
        $rules = ['string', 'max:80', 'regex:/^[a-z0-9_]+$/'];
        if (app()->bound(QueryableEntityRegistryContract::class)) {
            $keys = array_keys(app(QueryableEntityRegistryContract::class)->all());
            if ($keys !== []) {
                $rules[] = Rule::in($keys);
            }
        }

        return $rules;
    }
}
