<?php

namespace Modules\AiAgentStudio\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiAgentStudio\Models\AiKnowledgeCandidate;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa bản ghi Phòng chờ Q&A
 * (`AiKnowledgeCandidate`) kèm bản đối chiếu đang có trong Kho Tri thức.
 *
 * @mixin AiKnowledgeCandidate
 * =====================================================================
 */
class AiKnowledgeCandidateResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id'                     => (int) $this->id,
            'knowledge_domain'       => (string) $this->knowledge_domain,
            'knowledge_type'         => (string) $this->knowledge_type,
            'source_type'            => (string) $this->source_type,
            'category'               => $this->category,
            'question'               => (string) $this->question,
            'normalized_question'    => $this->normalized_question,
            'condition_text'         => $this->condition_text,
            'answer'                 => (string) $this->answer,
            'tags'                   => is_array($this->tags_json) ? array_values($this->tags_json) : [],
            'relation_type'          => $this->relation_type?->value ?? 'new',
            'relation_label'         => $this->relation_type?->label() ?? '',
            'relation_color'         => $this->relation_type?->color() ?? 'primary',
            'similarity_score'       => round((float) $this->similarity_score, 4),
            'relation_reason'        => $this->relation_reason,
            'dynamic_price_risk'     => (bool) $this->dynamic_price_risk,
            'price_risk_reasons'     => is_array($this->price_risk_reasons_json) ? array_values($this->price_risk_reasons_json) : [],
            'source_module'          => (string) $this->source_module,
            'source_conversation_id' => $this->source_conversation_id !== null ? (int) $this->source_conversation_id : null,
            'source_message_ids'     => is_array($this->source_message_ids_json) ? array_values($this->source_message_ids_json) : [],
            'answer_actor'           => (string) $this->answer_actor,
            'evidence_count'         => (int) $this->evidence_count,
            'status'                 => $this->status?->value ?? 'pending',
            'status_label'           => $this->status?->label() ?? '',
            'matched_knowledge_id'   => $this->matched_knowledge_id !== null ? (int) $this->matched_knowledge_id : null,
            'matched_knowledge'      => $this->whenLoaded('matchedKnowledge', function () {
                if ($this->matchedKnowledge === null) {
                    return null;
                }

                return [
                    'id'                => (int) $this->matchedKnowledge->id,
                    'category'          => $this->matchedKnowledge->category,
                    'title_or_question' => (string) $this->matchedKnowledge->title_or_question,
                    'content_or_answer' => (string) $this->matchedKnowledge->content_or_answer,
                    'is_approved'       => (bool) $this->matchedKnowledge->is_approved,
                    'usage_count'       => (int) $this->matchedKnowledge->usage_count,
                ];
            }),
            'published_knowledge_id' => $this->published_knowledge_id !== null ? (int) $this->published_knowledge_id : null,
            'review_note'            => $this->review_note,
            'reviewed_at'            => $this->reviewed_at?->toIso8601String(),
            'created_at'             => $this->created_at?->toIso8601String(),
            'updated_at'             => $this->updated_at?->toIso8601String(),
        ];
    }
}
