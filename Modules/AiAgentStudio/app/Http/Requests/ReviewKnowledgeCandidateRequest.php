<?php

namespace Modules\AiAgentStudio\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: FormRequest validate hành động duyệt 1 ứng viên Q&A
 * trong Phòng chờ (`POST /knowledge-candidates/{candidate}/review`).
 * =====================================================================
 */
class ReviewKnowledgeCandidateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action'              => ['required', 'string', Rule::in(['approve_new', 'merge_variant', 'update_existing', 'replace_existing', 'keep_existing', 'reject'])],
            'question'            => ['nullable', 'string', 'max:2000'],
            'answer'              => ['nullable', 'string', 'max:8000'],
            'category'            => ['nullable', 'string', 'max:80'],
            'target_knowledge_id' => ['nullable', 'integer', 'exists:ai_agent_knowledge_items,id'],
            'review_note'         => ['nullable', 'string', 'max:1000'],
        ];
    }
}
