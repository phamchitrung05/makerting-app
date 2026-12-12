<?php

namespace Modules\OmniInbox\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\OmniInbox\Enums\QaExampleSourceType;
use Modules\OmniInbox\Models\InboxQaExample;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa JSON trả về cho 1 bản ghi `InboxQaExample`
 * phục vụ tab **AI Học** bên cạnh tab Media trên màn hình Live Chat.
 * =====================================================================
 *
 * @mixin InboxQaExample
 */
class InboxQaExampleResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển đổi `InboxQaExample` sang mảng dữ liệu JSON cho Frontend.
     * INPUT: Request $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $sourceEnum = QaExampleSourceType::tryFrom((string) $this->source_type) ?? QaExampleSourceType::Manual;
        $tags = is_array($this->tags_json)
            ? array_values(array_filter(array_map(static fn ($t): string => trim((string) $t), $this->tags_json)))
            : [];

        return [
            'id'                     => (int) $this->id,
            'inbox_channel_id'       => $this->inbox_channel_id ? (int) $this->inbox_channel_id : null,
            'source_conversation_id' => $this->source_conversation_id ? (int) $this->source_conversation_id : null,
            'source_message_id'      => $this->source_message_id ? (int) $this->source_message_id : null,
            'source_type'            => $sourceEnum->value,
            'source_label'           => $sourceEnum->label(),
            'category'               => $this->category,
            'customer_question'      => (string) $this->customer_question,
            'ai_original_answer'     => $this->ai_original_answer,
            'staff_answer'           => (string) $this->staff_answer,
            'tags'                   => $tags,
            'is_approved'            => (bool) $this->is_approved,
            'usage_count'            => (int) ($this->usage_count ?? 0),
            'approved_by'            => $this->approved_by ? (int) $this->approved_by : null,
            'approved_at'            => $this->approved_at?->toIso8601String(),
            'created_at'             => $this->created_at?->toIso8601String(),
            'updated_at'             => $this->updated_at?->toIso8601String(),
        ];
    }
}
