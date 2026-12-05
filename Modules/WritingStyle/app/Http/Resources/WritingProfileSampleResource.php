<?php

namespace Modules\WritingStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Serialize từng bài viết mẫu nguồn (`WritingProfileSample`).
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : WritingProfileSample model và Request.
 * - OUTPUT: array chuẩn cho WritingProfileResource / API.
 * =====================================================================
 */
class WritingProfileSampleResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Serialize thông tin bài mẫu nguồn và chỉ số định lượng riêng.
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id'           => $this->id,
            'source_type'  => $this->source_type,
            'source_label' => $this->source_label,
            'source_url'   => $this->source_url,
            'raw_content'  => $this->raw_content,
            'word_count'   => (int) $this->word_count,
            'metrics_json' => $this->metrics_json,
            'sort_order'   => (int) $this->sort_order,
            'created_at'   => $this->created_at?->toIso8601String(),
            'updated_at'   => $this->updated_at?->toIso8601String(),
        ];
    }
}
