<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu cập nhật mục tri thức (partial update)
 * trong `AiAgentStudio`.
 * =====================================================================
 */
class UpdateKnowledgeItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu cập nhật mục tri thức.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'knowledge_domain'  => ['sometimes', 'required', 'string', Rule::in(KnowledgeDomain::values())],
            'knowledge_type'    => ['sometimes', 'required', 'string', Rule::in(KnowledgeType::values())],
            'source_type'       => ['sometimes', 'required', 'string', Rule::in(KnowledgeSourceType::values())],
            'category'          => ['sometimes', 'nullable', 'string', 'max:100'],
            'title_or_question' => ['sometimes', 'required', 'string', 'max:4000'],
            'condition_text'    => ['sometimes', 'nullable', 'string', 'max:2000'],
            'original_answer'   => ['sometimes', 'nullable', 'string', 'max:10000'],
            'content_or_answer' => ['sometimes', 'required', 'string', 'max:12000'],
            'tags_json'         => ['sometimes', 'nullable', 'array', 'max:20'],
            'tags_json.*'       => ['string', 'max:60'],
            'channel_scope_id'  => ['sometimes', 'nullable', 'integer', 'min:1'],
            'is_approved'       => ['sometimes', 'boolean'],
            'anonymize'         => ['sometimes', 'boolean'],
        ];
    }
}
