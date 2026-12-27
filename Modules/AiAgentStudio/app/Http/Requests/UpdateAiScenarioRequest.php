<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class UpdateAiScenarioRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title'            => ['sometimes', 'required', 'string', 'max:250'],
            'knowledge_domain' => ['sometimes', 'string', 'max:64'],
            'trigger_summary'  => ['sometimes', 'required', 'string', 'max:4000'],
            'signals'          => ['sometimes', 'array'],
            'signals.*'        => ['string', 'max:120'],
            'exclusions'       => ['sometimes', 'array'],
            'exclusions.*'     => ['string', 'max:250'],
            'do_guidelines'    => ['sometimes', 'required', 'string', 'max:6000'],
            'dont_guidelines'  => ['sometimes', 'nullable', 'string', 'max:6000'],
            'examples'         => ['sometimes', 'array'],
            'agent_ids'        => ['sometimes', 'array'],
            'agent_ids.*'      => ['integer', 'exists:ai_agents,id'],
            'change_note'      => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }
}
