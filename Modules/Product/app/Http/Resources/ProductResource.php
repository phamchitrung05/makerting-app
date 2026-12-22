<?php

namespace Modules\Product\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Seo\Contracts\SeoMetadataServiceContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển đổi Model `Product` thành JSON cho API Admin.
 * =====================================================================
 *
 * Xuất toàn bộ thuộc tính cốt lõi của sản phẩm kèm `slug`, `categories`,
 * `tags`, media đại diện (`thumbnail_media_id`, `thumbnail_url`), gallery
 * (`gallery_media_ids`, `gallery_items`) và cấu hình `seo` (nếu đã nạp).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuẩn hóa payload trả về frontend Vue.
 * =====================================================================
 *
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng payload JSON cho một bản ghi `Product`.
     * =====================================================================
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: không (đọc các quan hệ đã eager load hoặc fallback an toàn).
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $statusEnum = ProductStatus::tryFrom((string) $this->status) ?? ProductStatus::Active;

        $thumbUsage = $this->resource->relationLoaded('thumbnailUsage')
            ? $this->thumbnailUsage
            : $this->thumbnailUsage()->with('mediaAsset.media')->first();
        $thumbAsset = $thumbUsage?->mediaAsset;
        $thumbDto = $thumbAsset ? MediaItemDto::fromModel($thumbAsset) : null;

        $galleryUsages = $this->resource->relationLoaded('galleryUsages')
            ? $this->galleryUsages
            : $this->galleryUsages()->with('mediaAsset.media')->get();

        $galleryItems = $galleryUsages
            ->map(static function ($usage): ?array {
                $asset = $usage?->mediaAsset;
                if (! $asset) {
                    return null;
                }
                $dto = MediaItemDto::fromModel($asset);

                return [
                    'id'        => (int) $asset->id,
                    'title'     => $asset->title,
                    'kind'      => $asset->kind,
                    'url'       => $dto->url,
                    'thumb_url' => $dto->conversions['thumb'] ?? $dto->url,
                ];
            })
            ->filter()
            ->values();

        $seoMeta = $this->resource->relationLoaded('seoMetadata') ? $this->seoMetadata : null;
        $seoResolved = (
            $this->resource->relationLoaded('seoMetadata')
            && interface_exists(SeoMetadataServiceContract::class)
            && app()->bound(SeoMetadataServiceContract::class)
        )
            ? app(SeoMetadataServiceContract::class)->resolve($this->resource)
            : null;
        $variants = $this->resource->relationLoaded('variants')
            ? $this->variants
            : $this->variants()->with('priceTiers')->get();

        $productPriceTiers = ($this->resource->relationLoaded('priceTiers')
            ? $this->priceTiers
            : $this->priceTiers()->get())
            ->map(static fn ($tier): array => [
                'id'      => (int) $tier->id,
                'min_qty' => (int) $tier->min_qty,
                'max_qty' => $tier->max_qty !== null ? (int) $tier->max_qty : null,
                'price'   => (float) $tier->price,
                'note'    => $tier->note,
            ])->values()->all();

        $variantItems = $variants->map(function ($v): array {
            $tiers = ($v->relationLoaded('priceTiers') ? $v->priceTiers : $v->priceTiers()->get())
                ->map(static fn ($tier): array => [
                    'id'      => (int) $tier->id,
                    'min_qty' => (int) $tier->min_qty,
                    'max_qty' => $tier->max_qty !== null ? (int) $tier->max_qty : null,
                    'price'   => (float) $tier->price,
                    'note'    => $tier->note,
                ])->values()->all();

            return [
                'id'               => (int) $v->id,
                'name'             => $v->name,
                'sku'              => $v->sku,
                'price'            => (float) $v->price,
                'compare_at_price' => $v->compare_at_price !== null ? (float) $v->compare_at_price : null,
                'unit'             => (string) ($v->unit ?: ($this->unit ?: 'cái')),
                'min_order_qty'    => (int) $v->min_order_qty,
                'stock_qty'        => $v->stock_qty !== null ? (int) $v->stock_qty : null,
                'is_default'       => (bool) $v->is_default,
                'is_active'        => (bool) $v->is_active,
                'sort_order'       => (int) $v->sort_order,
                'price_tiers'      => $tiers,
            ];
        })->values()->all();

        return [
            'id'                 => (int) $this->id,
            'name'               => $this->name,
            'sku'                => $this->sku,
            'slug'               => $this->slug?->slug ?? '',
            'short_description'  => $this->short_description,
            'description'        => $this->description,
            'consultation_notes' => $this->consultation_notes,
            'specifications'     => $this->specifications_json ?? [],
            'price'              => (float) $this->price,
            'compare_at_price'   => $this->compare_at_price !== null ? (float) $this->compare_at_price : null,
            'price_tiers'        => $productPriceTiers,
            'unit'               => (string) ($this->unit ?: 'cái'),
            'min_order_qty'      => (int) $this->min_order_qty,
            'stock_qty'          => $this->stock_qty !== null ? (int) $this->stock_qty : null,
            'status'             => $statusEnum->value,
            'status_label'       => $statusEnum->label(),
            'status_color'       => $statusEnum->color(),
            'has_variants'       => (bool) $this->has_variants,
            'variants_count'     => count($variantItems),
            'variants'           => $variantItems,
            'is_featured'        => (bool) $this->is_featured,
            'sort_order'         => (int) $this->sort_order,
            'categories'         => $this->categories->map(static fn ($c): array => [
                'id'   => (int) $c->id,
                'name' => $c->name,
            ])->values()->all(),
            'category_ids'       => $this->categories->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
            'tags'               => $this->tags->map(static fn ($t): array => [
                'id'   => (int) $t->id,
                'name' => $t->name,
            ])->values()->all(),
            'tag_ids'            => $this->tags->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all(),
            'thumbnail_media_id' => $thumbAsset ? (int) $thumbAsset->id : null,
            'thumbnail_url'      => $thumbDto ? ($thumbDto->conversions['thumb'] ?? $thumbDto->url) : null,
            'gallery_media_ids'  => $galleryItems->pluck('id')->values()->all(),
            'gallery_items'      => $galleryItems->all(),
            'seo'                => $seoMeta ? [
                'focus_keyword'   => $seoMeta->focus_keyword,
                'seo_title'       => $seoMeta->seo_title,
                'seo_description' => $seoMeta->seo_description,
                'canonical_url'   => $seoMeta->canonical_url,
                'robots_index'    => (bool) $seoMeta->robots_index,
                'robots_follow'   => (bool) $seoMeta->robots_follow,
                'og_title'        => $seoMeta->og_title,
                'og_description'  => $seoMeta->og_description,
                'og_image_id'     => $seoMeta->og_image_id ? (int) $seoMeta->og_image_id : null,
                'og_image_url'    => $seoMeta->og_image_id ? $this->resolveOgImageUrl($seoMeta) : null,
                'schema_org_json' => $seoMeta->schema_org_json,
            ] : null,
            'seo_resolved'       => $seoResolved,
            'created_at'         => $this->created_at?->toIso8601String(),
            'updated_at'         => $this->updated_at?->toIso8601String(),
        ];
    }
}
