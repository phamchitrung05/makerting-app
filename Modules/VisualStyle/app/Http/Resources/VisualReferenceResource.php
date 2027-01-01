<?php

namespace Modules\VisualStyle\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaPresenter;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Resource chuẩn hóa dữ liệu trả về cho 1 chất liệu/ảnh
 * tham chiếu (`VisualReference`), gồm mô tả tìm kiếm, trạng thái vector,
 * DNA riêng theo ngăn chất liệu, `dna_view` dựng sẵn nhãn tiếng Việt và cờ `needs_reanalysis` báo cần giải mã
 * lại khi phân tích cũ đã stale hoặc đổi sang ngăn có danh mục khác.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(): xuất JSON chi tiết của `VisualReference`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chất liệu và các quan hệ đã nạp.
 * - OUTPUT: Dữ liệu chất liệu kèm màu gốc nếu đã chọn kiểu phối.
 * =====================================================================
 *
 * @mixin VisualReference
 */
class VisualReferenceResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Chuyển model `VisualReference` sang mảng JSON API.
     * INPUT : Request $request. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $category = VisualIngredientCategory::tryFrom((string) ($this->ingredient_category ?: 'full_design'))
            ?? VisualIngredientCategory::FullDesign;

        $needsReanalysis = false;
        if ($this->relationLoaded('latestAnalysis')) {
            $latestAnalysis = $this->resource->getRelation('latestAnalysis');
            $needsReanalysis = $latestAnalysis === null
                ? (bool) $this->resource->getAttribute('analyses_exists')
                : app(VisualIngredientDnaSchemaService::class)->requiresReanalysis(
                    $latestAnalysis->ingredient_category,
                    $category->value,
                );
        }

        return [
            'id'                   => (int) $this->id,
            'media_asset_id'       => $this->media_asset_id,
            'title'                => $this->title,
            'ingredient_category'  => $category->value,
            'default_role'         => $category->defaultRole()->value,
            'media'                => $this->whenLoaded('mediaAsset', function () {
                if ($this->mediaAsset === null) {
                    return null;
                }
                $dto = MediaItemDto::fromModel($this->mediaAsset);

                return [
                    'id'           => $dto->id,
                    'title'        => $dto->title,
                    'url'          => $dto->url,
                    'thumb_url'    => $dto->conversions['thumb'] ?? $dto->url,
                    'featured_url' => $dto->conversions['featured'] ?? $dto->url,
                    'width'        => $dto->width,
                    'height'       => $dto->height,
                ];
            }),
            'source_type'          => (string) $this->source_type,
            'source_url'           => $this->source_url,
            'external_source_id'   => $this->external_source_id,
            'pinterest_board_id'   => $this->pinterest_board_id,
            'order_id'             => $this->order_id,
            'source_note'          => $this->source_note,
            'search_description'   => $this->search_description,
            'tags_json'            => is_array($this->tags_json) ? array_values($this->tags_json) : [],
            'usage_scope'          => (string) $this->usage_scope,
            'allow_image_gen_ref'  => (bool) $this->allow_image_gen_ref,
            'crop_rect_json'       => $this->crop_rect_json,
            'revision'             => (int) $this->revision,
            'sha256'               => $this->sha256,
            'phash'                => $this->phash,
            'dhash'                => $this->dhash,
            'duplicate_family_key' => $this->duplicate_family_key,
            'python_metrics_json'  => $this->python_metrics_json,
            'status'               => (string) $this->status,
            'indexed_at'           => $this->indexed_at?->toIso8601String(),
            'has_vector'           => $this->indexed_at !== null,
            'needs_reanalysis'     => $needsReanalysis,
            'latest_analysis'      => $this->whenLoaded('latestAnalysis', function () use ($category) {
                if ($this->latestAnalysis === null) {
                    return null;
                }

                return [
                    'id'                  => (int) $this->latestAnalysis->id,
                    'reference_revision'  => (int) $this->latestAnalysis->reference_revision,
                    'schema_version'      => (string) $this->latestAnalysis->schema_version,
                    'ingredient_category' => $this->latestAnalysis->ingredient_category,
                    'ingredient_dna'      => $this->latestAnalysis->ingredient_dna_json,
                    'palette_source_colors' => $this->latestAnalysis->diagnostics_json['palette_source_colors'] ?? null,
                    'dna_view'            => app(VisualIngredientDnaPresenter::class)->present(
                        $category->value,
                        is_array($this->latestAnalysis->raw_dna_json) ? $this->latestAnalysis->raw_dna_json : [],
                        $this->latestAnalysis->ingredient_dna_json,
                    ),
                    'raw_dna_json'        => $this->latestAnalysis->raw_dna_json,
                    'section_states'      => $this->latestAnalysis->section_states_json,
                    'content_exclusions'  => $this->latestAnalysis->content_exclusions_json,
                    'confidence'          => $this->latestAnalysis->confidence,
                    'is_stale'            => (bool) $this->latestAnalysis->is_stale,
                    'model_name'          => $this->latestAnalysis->model_name,
                    'provider_key'        => $this->latestAnalysis->provider_key,
                    'created_at'          => $this->latestAnalysis->created_at?->toIso8601String(),
                ];
            }),
            'created_at'           => $this->created_at?->toIso8601String(),
            'updated_at'           => $this->updated_at?->toIso8601String(),
        ];
    }
}
