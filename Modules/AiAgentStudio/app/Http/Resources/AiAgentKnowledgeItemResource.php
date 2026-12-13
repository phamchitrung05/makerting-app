<?php

namespace Modules\AiAgentStudio\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu `AiAgentKnowledgeItem` trả về
 * cho Admin Studio Knowledge API (`AiAgentKnowledgeItemResource`).
 * =====================================================================
 *
 * Xuất kèm các nhãn tiếng Việt (`domain_label`, `type_label`, `source_label`),
 * mảng tags sạch và mốc thời gian chuẩn ISO-8601 cho Vue VDataTableServer.
 *
 * @mixin AiAgentKnowledgeItem
 */
class AiAgentKnowledgeItemResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `AiAgentKnowledgeItem` sang mảng JSON chuẩn API.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $domainEnum = KnowledgeDomain::tryFrom((string) $this->knowledge_domain);
        $typeEnum = KnowledgeType::tryFrom((string) $this->knowledge_type);
        $sourceEnum = KnowledgeSourceType::tryFrom((string) $this->source_type);

        return [
            'id'                => (int) $this->id,
            'knowledge_domain'  => (string) $this->knowledge_domain,
            'domain_label'      => $domainEnum?->label() ?? (string) $this->knowledge_domain,
            'knowledge_type'    => (string) $this->knowledge_type,
            'type_label'        => $typeEnum?->label() ?? (string) $this->knowledge_type,
            'source_type'       => (string) ($this->source_type ?: KnowledgeSourceType::Manual->value),
            'source_label'      => $sourceEnum?->label() ?? (string) ($this->source_type ?: 'Thủ công'),
            'category'          => $this->category,
            'title_or_question' => (string) $this->title_or_question,
            'condition_text'    => $this->condition_text,
            'original_answer'   => $this->original_answer,
            'content_or_answer' => (string) $this->content_or_answer,
            'tags_json'         => $this->normalizedTags(),
            'source_module'     => $this->source_module,
            'source_ref_type'   => $this->source_ref_type,
            'source_ref_id'     => $this->source_ref_id !== null ? (int) $this->source_ref_id : null,
            'channel_scope_id'  => $this->channel_scope_id !== null ? (int) $this->channel_scope_id : null,
            'is_approved'       => (bool) $this->is_approved,
            'usage_count'       => (int) ($this->usage_count ?? 0),
            'approved_by'       => $this->approved_by !== null ? (int) $this->approved_by : null,
            'approved_at'       => $this->approved_at?->toISOString(),
            'created_by'        => $this->created_by !== null ? (int) $this->created_by : null,
            'created_at'        => $this->created_at?->toISOString(),
            'updated_at'        => $this->updated_at?->toISOString(),
        ];
    }
}
