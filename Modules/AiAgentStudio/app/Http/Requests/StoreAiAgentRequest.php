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
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới AI Agent trong Studio.
 * =====================================================================
 *
 * Kiểm tra `code` duy nhất, `module_scope`, giới hạn `temperature`/`max_steps`/
 * `max_tokens`, danh sách `enabled_tools_json`, `output_schema_json` và sự
 * tương khớp giữa `ai_provider_id` với `ai_model_id` (nếu cùng chỉ định).
 * =====================================================================
 */
class StoreAiAgentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu tạo mới Agent.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        $maxStepsLimit = max(1, (int) config('aiagentstudio.max_steps_limit', 15));

        return [
            'code' => [
                'required',
                'string',
                'max:80',
                'regex:/^[a-z0-9][a-z0-9._-]*$/',
                Rule::unique('ai_agents', 'code'),
            ],
            'name' => ['required', 'string', 'max:160'],
            'module_scope' => ['nullable', 'string', Rule::in(AiAgent::MODULE_SCOPES)],
            'description' => ['nullable', 'string', 'max:2000'],
            'system_prompt' => ['required', 'string', 'max:50000'],
            'ai_provider_id' => ['nullable', 'integer', 'exists:ai_providers,id'],
            'ai_model_id' => ['nullable', 'integer', 'exists:ai_models,id'],
            'writing_profile_id' => ['nullable', 'integer', 'min:1'],
            'temperature' => ['nullable', 'numeric', 'min:0', 'max:2'],
            'max_steps' => ['nullable', 'integer', 'min:1', 'max:' . $maxStepsLimit],
            'max_tokens' => ['nullable', 'integer', 'min:64', 'max:128000'],
            'enabled_tools_json' => ['nullable', 'array'],
            'enabled_tools_json.*' => ['string', 'max:120'],
            'enabled_skills_json' => ['nullable', 'array'],
            'enabled_skills_json.*' => ['string', 'max:100'],
            'allowed_knowledge_domains_json' => ['nullable', 'array'],
            'allowed_knowledge_domains_json.*' => ['string', Rule::in(KnowledgeDomain::values())],
            'allowed_query_entities_json' => ['nullable', 'array'],
            'allowed_query_entities_json.*' => $this->queryEntityItemRules(),
            'output_schema_json' => ['nullable', 'array'],
            'is_active' => ['nullable', 'boolean'],
            'scenarios_enabled' => ['nullable', 'boolean'],
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra bổ sung `ai_model_id` phải thuộc đúng `ai_provider_id`.
     * INPUT: Validator $validator. OUTPUT: void.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $providerId = $this->input('ai_provider_id');
            $modelId = $this->input('ai_model_id');

            if ($providerId !== null && $modelId !== null) {
                $belongs = AiModel::query()
                    ->whereKey((int) $modelId)
                    ->where('ai_provider_id', (int) $providerId)
                    ->exists();

                if (! $belongs) {
                    $v->errors()->add('ai_model_id', 'Model đã chọn không thuộc nhà cung cấp AI tương ứng.');
                }
            }

            $writingProfileId = $this->input('writing_profile_id');
            if ($writingProfileId !== null && app()->bound(WritingStyleProviderContract::class)) {
                if (! app(WritingStyleProviderContract::class)->profileExistsAndUsable((int) $writingProfileId)) {
                    $v->errors()->add('writing_profile_id', 'Hồ sơ Văn phong đã chọn không tồn tại hoặc chưa ở trạng thái khả dụng.');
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
