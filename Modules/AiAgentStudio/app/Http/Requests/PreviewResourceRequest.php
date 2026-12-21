<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate yêu cầu chạy thử chỉ đọc (Preview / Playground)
 * trên một Nguồn dữ liệu (`QueryableEntity`) của `AiAgentStudio`.
 * =====================================================================
 */
class PreviewResourceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('agent.view') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'mode'            => ['sometimes', 'string', Rule::in(['query', 'aggregate'])],
            'agent_id'        => ['nullable', 'integer', 'exists:ai_agents,id'],
            'keyword'         => ['nullable', 'string', 'max:200'],
            'fields'          => ['nullable', 'array'],
            'fields.*'        => ['string', 'max:80'],
            'filters'         => ['nullable', 'array'],
            'filters_json'    => ['nullable', 'string', 'max:4000'],
            'includes'        => ['nullable', 'array'],
            'includes.*'      => ['string', 'max:80'],
            'sort'            => ['nullable', 'string', 'max:80'],
            'sorts'           => ['nullable', 'array'],
            'cursor'          => ['nullable', 'string', 'max:2048'],
            'limit'           => ['nullable', 'integer', 'min:1', 'max:' . max(1, (int) config('aiagentstudio.generic_tools.max_limit', 100))],
            'operation'       => ['nullable', 'string', Rule::in(['count', 'sum'])],
            'field'           => ['nullable', 'string', 'max:80'],
            'group_by'        => ['nullable', 'array', 'max:1'],
            'group_by.*'      => ['string', 'max:80'],
        ];
    }
}
