<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Validate dữ liệu tạo mới mục tri thức trong
 * `AiAgentStudio` (hỗ trợ cả form Quản trị & Sandbox Lưu nhanh).
 * =====================================================================
 */
class StoreKnowledgeItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * CHỨC NĂNG: Quy tắc kiểm tra dữ liệu tạo mới mục tri thức.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function rules(): array
    {
        return [
            'knowledge_domain'  => ['required', 'string', Rule::in(KnowledgeDomain::values())],
            'knowledge_type'    => ['required', 'string', Rule::in(KnowledgeType::values())],
            'source_type'       => ['nullable', 'string', Rule::in(KnowledgeSourceType::values())],
            'category'          => ['nullable', 'string', 'max:100'],
            'title_or_question' => ['required', 'string', 'max:4000'],
            'condition_text'    => ['nullable', 'string', 'max:2000'],
            'original_answer'   => ['nullable', 'string', 'max:10000'],
            'content_or_answer' => ['required', 'string', 'max:12000'],
            'tags_json'         => ['nullable', 'array', 'max:20'],
            'tags_json.*'       => ['string', 'max:60'],
            'source_module'     => ['nullable', 'string', 'max:48'],
            'source_ref_type'   => ['nullable', 'string', 'max:48'],
            'source_ref_id'     => ['nullable', 'integer', 'min:1'],
            'channel_scope_id'  => ['nullable', 'integer', 'min:1'],
            'is_approved'       => ['nullable', 'boolean'],
            'anonymize'         => ['nullable', 'boolean'],
        ];
    }
}
