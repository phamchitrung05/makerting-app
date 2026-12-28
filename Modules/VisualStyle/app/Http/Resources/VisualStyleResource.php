<?php

namespace Modules\VisualStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Serialize hồ sơ VisualStyle kèm DNA 5 nhóm, ảnh tham
 * chiếu, shots và taxonomy cho API/UI.
 * =====================================================================
 *
 * Chuyển model VisualStyle thành JSON chuẩn cho trang List/Create/Edit
 * và luồng polling giải mã ảnh:
 * - Xuất `slug` qua accessor `slug_text` của trait HasSlug.
 * - Xuất `reference_media` (dùng MediaItemDto) khi relation được eager load.
 * - Xuất `categories`, `tags`, `shots` khi đã eager load.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): Serialize thuộc tính hồ sơ và quan hệ đã nạp.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : VisualStyle và Request.
 * - OUTPUT: array chuẩn cho BaseResponse.
 * =====================================================================
 */
class VisualStyleResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Serialize VisualStyle và các quan hệ đã eager load
     * =====================================================================
     *
     * INPUT:
     * - Request $request
     *
     * OUTPUT:
     * - array hồ sơ Visual Style đầy đủ
     *
     * SIDE EFFECT:
     * - Chỉ đọc model và quan hệ đã nạp; không ghi DB.
     *
     * EXCEPTION/TRANSACTION:
     * - Không mở transaction.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                      => $this->id,
            'name'                    => $this->name,
            'slug'                    => $this->slug_text,
            'description'             => $this->description,
            'reference_media_id'      => $this->reference_media_id,
            'reference_media'         => $this->whenLoaded('referenceMedia', function () {
                if ($this->referenceMedia === null) {
                    return null;
                }

                $dto = MediaItemDto::fromModel($this->referenceMedia);

                return [
                    'id'          => $dto->id,
                    'kind'        => $dto->kind,
                    'visibility'  => $dto->visibility,
                    'title'       => $dto->title,
                    'alt_text'    => $dto->altText,
                    'url'         => $dto->url,
                    'thumb_url'   => $dto->conversions['thumb'] ?? $dto->url,
                    'mime'        => $dto->mime,
                    'width'       => $dto->width,
                    'height'      => $dto->height,
                    'conversions' => $dto->conversions,
                ];
            }),
            'dna_json'                => $this->dna_json,
            'draft_dna_json'          => $this->draft_dna_json,
            'field_locks_json'        => $this->field_locks_json,
            'schema_version'          => $this->schema_version,
            'design_type'             => $this->design_type ?: 'product_photo',
            'compiled_prompt_preview' => $this->compiled_prompt_preview,
            'negative_prompt'         => $this->negative_prompt,
            'analysis_meta_json'      => $this->analysis_meta_json,
            'status'                  => $this->status,
            'version'                 => (int) $this->version,
            'active_version_number'   => (int) ($this->active_version_number ?: $this->version ?: 1),
            'is_enabled'              => (bool) $this->is_enabled,
            'analyzed_at'             => $this->analyzed_at?->toIso8601String(),
            'categories'              => $this->whenLoaded('categories', fn () => $this->categories->map(fn ($c) => [
                'id'   => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
            ])->values()),
            'tags'                    => $this->whenLoaded('tags', fn () => $this->tags->map(fn ($t) => [
                'id'   => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
            ])->values()),
            'shots'                   => $this->whenLoaded(
                'shots',
                fn () => VisualStyleShotResource::collection($this->shots)->resolve(),
            ),
            'shots_count'             => $this->whenCounted('shots'),
            'created_by'              => $this->created_by,
            'updated_by'              => $this->updated_by,
            'created_at'              => $this->created_at?->toIso8601String(),
            'updated_at'              => $this->updated_at?->toIso8601String(),
        ];
    }
}
