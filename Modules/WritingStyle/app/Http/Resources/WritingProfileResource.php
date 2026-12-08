<?php

namespace Modules\WritingStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\WritingStyle\Services\DnaBlueprintService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Serialize hồ sơ `WritingProfile` kèm 7 DNA đã hydrate
 * tương thích ngược theo `DnaBlueprintService`, bài mẫu và taxonomy.
 * =====================================================================
 *
 * - Tự động hydrate `dna_json` khi có dữ liệu (giúp hồ sơ cũ trong DB
 *   tự được bổ sung các field mới khai báo trong `config/dna_blueprint.php`).
 * - Xuất thêm `effective_dna_json` (gộp `dna_json` + `overrides_json`)
 *   để giao diện chỉnh sửa và Phòng thử Văn phong dùng trực tiếp.
 * - Xuất `slug` qua accessor `slug_text` của trait `HasSlug`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : WritingProfile model và Request.
 * - OUTPUT: array chuẩn cho BaseResponse.
 * =====================================================================
 */
class WritingProfileResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Serialize hồ sơ WritingProfile và các quan hệ đã eager load.
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: chỉ đọc model & blueprint.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DnaBlueprintService $blueprint */
        $blueprint = app(DnaBlueprintService::class);

        $contentType = (string) ($this->content_type ?? '');
        $rawDna = is_array($this->dna_json) ? $this->dna_json : null;
        $overrides = is_array($this->overrides_json) ? $this->overrides_json : null;

        $hydratedDna = $rawDna !== null ? $blueprint->hydrate($rawDna, [], $contentType) : null;
        $effectiveDna = $rawDna !== null ? $blueprint->hydrate($rawDna, $overrides ?? [], $contentType) : null;

        return [
            'id'                     => $this->id,
            'name'                   => $this->name,
            'slug'                   => $this->slug_text,
            'description'            => $this->description,
            'content_type'           => $this->content_type,
            'objective'              => $this->objective,
            'language'               => $this->language,
            'status'                 => $this->status,
            'is_active'              => (bool) $this->is_active,
            'is_default'             => (bool) $this->is_default,
            'dna_schema_version'     => (int) $this->dna_schema_version,
            'dna_json'               => $hydratedDna,
            'overrides_json'         => $overrides,
            'effective_dna_json'     => $effectiveDna,
            'metrics_json'           => $this->metrics_json,
            'compiled_system_prompt' => $this->compiled_system_prompt,
            'analysis_meta_json'     => $this->analysis_meta_json,
            'version'                => (int) $this->version,
            'last_error_code'        => $this->last_error_code,
            'last_error_message'     => $this->last_error_message,
            'analyzed_at'            => $this->analyzed_at?->toIso8601String(),
            'categories'             => $this->whenLoaded('categories', fn () => $this->categories->map(static fn ($c): array => [
                'id'   => $c->id,
                'name' => $c->name,
                'slug' => $c->slug,
            ])->values()),
            'tags'                   => $this->whenLoaded('tags', fn () => $this->tags->map(static fn ($t): array => [
                'id'   => $t->id,
                'name' => $t->name,
                'slug' => $t->slug,
            ])->values()),
            'samples'                => $this->whenLoaded(
                'samples',
                fn () => WritingProfileSampleResource::collection($this->samples)->resolve($request),
            ),
            'samples_count'          => $this->whenCounted('samples'),
            'created_by'             => $this->created_by,
            'updated_by'             => $this->updated_by,
            'created_at'             => $this->created_at?->toIso8601String(),
            'updated_at'             => $this->updated_at?->toIso8601String(),
        ];
    }
}
