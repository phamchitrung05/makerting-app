<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeSourceType;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\AiAgentStudio\Models\AiAgentKnowledgeItem;
use Modules\OmniInbox\Enums\QaExampleSourceType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa JSON trả về cho tab **AI Học** bên cạnh
 * tab Media trên Live Chat (`InboxQaExampleResource`).
 * =====================================================================
 *
 * Đọc trực tiếp từ `AiAgentKnowledgeItem` (Kho Tri thức chung Studio),
 * giữ nguyên cấu trúc JSON tương thích cho `OmniChatContextLearningTab.vue`.
 *
 * @mixin AiAgentKnowledgeItem
 */
class InboxQaExampleResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển đổi `AiAgentKnowledgeItem` sang JSON chuẩn UI Live Chat.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var AiAgentKnowledgeItem $resource */
        $resource = $this->resource;
        $sourceTypeRaw = (string) ($resource->source_type ?? QaExampleSourceType::Manual->value);
        $sourceEnum = QaExampleSourceType::tryFrom($sourceTypeRaw) ?? QaExampleSourceType::Manual;
        $studioSource = KnowledgeSourceType::tryFrom($sourceTypeRaw);
        $domainEnum = KnowledgeDomain::tryFrom((string) $resource->knowledge_domain);
        $typeEnum = KnowledgeType::tryFrom((string) $resource->knowledge_type);

        $tags = is_array($resource->tags_json)
            ? array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $resource->tags_json)))
            : [];

        $sourceConversationId = $resource->source_ref_type === 'inbox_conversation' && $resource->source_ref_id
            ? (int) $resource->source_ref_id
            : null;

        return [
            'id'                     => (int) $resource->id,
            'inbox_channel_id'       => $resource->channel_scope_id ? (int) $resource->channel_scope_id : null,
            'source_conversation_id' => $sourceConversationId,
            'source_message_id'      => null,
            'source_type'            => $studioSource?->value ?? $sourceEnum->value,
            'source_label'           => $studioSource?->label() ?? $sourceEnum->label(),
            'knowledge_domain'       => (string) $resource->knowledge_domain,
            'domain_label'           => $domainEnum?->label() ?? (string) $resource->knowledge_domain,
            'knowledge_type'         => (string) $resource->knowledge_type,
            'type_label'             => $typeEnum?->label() ?? (string) $resource->knowledge_type,
            'category'               => $resource->category,
            'customer_question'      => (string) $resource->title_or_question,
            'ai_original_answer'     => $resource->original_answer,
            'staff_answer'           => (string) $resource->content_or_answer,
            'tags'                   => $tags,
            'is_approved'            => (bool) $resource->is_approved,
            'usage_count'            => (int) ($resource->usage_count ?? 0),
            'approved_by'            => $resource->approved_by ? (int) $resource->approved_by : null,
            'approved_at'            => $resource->approved_at?->toIso8601String(),
            'created_at'             => $resource->created_at?->toIso8601String(),
            'updated_at'             => $resource->updated_at?->toIso8601String(),
        ];
    }
}
