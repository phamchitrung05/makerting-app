<?php

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\InventoryCatalogSyncContract;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Services\Product\ProductAttributeNormalizer;
use Modules\Product\Services\Product\ProductVariantSyncService;
use Modules\Seo\Contracts\SeoMetadataServiceContract;
use Modules\Seo\Settings\SeoSettings;
use Modules\Taxonomy\Models\Category;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý nghiệp vụ CRUD cho module Product.
 * =====================================================================
 *
 * Điều phối thống kê KPI theo trạng thái (`active`, `draft`, `inactive`),
 * cấp danh sách options khởi tạo màn hình quản trị và xử lý transaction
 * tạo mới, cập nhật, xóa sản phẩm kèm đồng bộ slug, taxonomy (danh mục/thẻ),
 * media slots (`product.thumbnail`, `product.gallery`) và SEO metadata.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): trả `statuses`, `categories` thuộc scope `product`.
 * - statusCounts(): thống kê tổng, đang bán, nháp, ngưng bán trong 1 query.
 * - create(array $data, ?int $userId): tạo sản phẩm và đồng bộ quan hệ.
 * - update(Product $product, array $data, ?int $userId): khóa hàng & cập nhật.
 * - delete(Product $product): xóa mềm sản phẩm (giữ slug redirect 301).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng dữ liệu đã validate từ FormRequest + Model `Product`.
 * - OUTPUT: Instance `Product` đã đồng bộ đầy đủ quan hệ hoặc thống kê KPI.
 * =====================================================================
 */
class ProductService
{
    public function __construct(
        private readonly ?InventoryCatalogSyncContract $inventorySync = null,
        private readonly ProductAttributeNormalizer $attributeNormalizer = new ProductAttributeNormalizer(),
        private readonly ProductVariantSyncService $variantSyncService = new ProductVariantSyncService(),
    ) {}
    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình lựa chọn trạng thái và danh mục sản phẩm cho UI.
     * =====================================================================
     * INPUT: không.
     * OUTPUT: array{statuses: array, categories: array}.
     * SIDE EFFECT: đọc `categories` thuộc scope `product` (hoặc dùng chung `null`).
     * =====================================================================
     */
    public function options(): array
    {
        $categories = class_exists(Category::class)
            ? Category::query()
                ->where(static function ($q): void {
                    $q->where('scope', 'product')->orWhereNull('scope');
                })
                ->where('status', 'active')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'scope'])
                ->map(static fn (Category $cat): array => [
                    'id'    => (int) $cat->id,
                    'name'  => $cat->name,
                    'scope' => $cat->scope,
                ])
                ->values()
                ->all()
            : [];

        $seoContext = [
            'site_name'          => (string) config('app.name'),
            'canonical_base_url' => null,
            'title_template'     => '%title% | %site_name%',
            'canonical_prefix'   => 'product',
        ];

        if (class_exists(SeoSettings::class)) {
            try {
                $seoSettings = app(SeoSettings::class);
                $seoContext['canonical_base_url'] = $seoSettings->canonical_base_url ?: null;
                $seoContext['title_template'] = $seoSettings->title_template ?: '%title% | %site_name%';
            } catch (\Throwable) {
                // Bỏ qua khi bảng settings chưa seed trong test tối giản.
            }
        }

        return [
            'statuses'    => ProductStatus::options(),
            'categories'  => $categories,
            'seo_context' => $seoContext,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê nhanh số lượng sản phẩm theo từng trạng thái.
     * =====================================================================
     * INPUT: không.
     * OUTPUT: array{all: int, active: int, draft: int, inactive: int}.
     * SIDE EFFECT: chỉ đọc 1 câu truy vấn tổng hợp trên `products`.
     * =====================================================================
     */
    public function statusCounts(): array
    {
        $row = Product::query()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw("SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) as active_count")
            ->selectRaw("SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) as draft_count")
            ->selectRaw("SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) as inactive_count")
            ->first();

        return [
            'all'      => (int) ($row?->total_count ?? 0),
            'active'   => (int) ($row?->active_count ?? 0),
            'draft'    => (int) ($row?->draft_count ?? 0),
            'inactive' => (int) ($row?->inactive_count ?? 0),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới sản phẩm trong `DB::transaction` kèm slug, taxonomy,
     * media slots và SEO metadata.
     * =====================================================================
     * INPUT: array<string, mixed> $data, ?int $userId.
     * OUTPUT: Product đã eager load đầy đủ quan hệ.
     * SIDE EFFECT: INSERT `products`, `slugs`, `categorizables`, `taggables`,
     *              `media_asset_usages`, `seo_metadata`.
     * =====================================================================
     */
    public function create(array $data, ?int $userId = null): Product
    {
        return DB::transaction(function () use ($data, $userId): Product {
            $attributes = $this->attributeNormalizer->prepareAttributes($data, true, $userId);

            /** @var Product $product */
            $product = Product::query()->create($attributes);

            if (! empty($data['slug'])) {
                $product->syncSlugNow((string) $data['slug']);
            }

            $syncResult = $this->syncRelations($product, $data);
            $inventorySync = $this->resolveInventorySync();
            if ($inventorySync !== null) {
                $inventorySync->syncProduct((int) $product->id, $syncResult['created_variant_ids'], $userId);
            }

            return $product->fresh($this->detailRelations());
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khóa dòng (`lockForUpdate`) và cập nhật thông tin sản phẩm.
     * =====================================================================
     * INPUT: Product $product, array<string, mixed> $data, ?int $userId.
     * OUTPUT: Product đã làm mới quan hệ sau cập nhật.
     * SIDE EFFECT: UPDATE `products` và đồng bộ các quan hệ được gửi lên.
     * =====================================================================
     */
    public function update(Product $product, array $data, ?int $userId = null): Product
    {
        return DB::transaction(function () use ($product, $data, $userId): Product {
            /** @var Product $locked */
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            $attributes = $this->attributeNormalizer->prepareAttributes($data, false, $userId);
            if ($attributes !== []) {
                $locked->update($attributes);
            }

            if (array_key_exists('slug', $data) && trim((string) $data['slug']) !== '') {
                $desiredSlug = trim((string) $data['slug']);
                $currentSlug = (string) ($locked->slug?->slug ?? '');
                if ($desiredSlug !== $currentSlug) {
                    $locked->syncSlugNow($desiredSlug);
                }
            }

            $syncResult = $this->syncRelations($locked, $data);
            $inventorySync = $this->resolveInventorySync();
            if ($inventorySync !== null) {
                if ($syncResult['deleted_variant_ids'] !== []) {
                    $inventorySync->deleteVariants($syncResult['deleted_variant_ids']);
                }
                $inventorySync->syncProduct((int) $locked->id, $syncResult['created_variant_ids'], $userId);
            }

            return $locked->fresh($this->detailRelations());
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm sản phẩm và gỡ liên kết media usages.
     * =====================================================================
     * INPUT: Product $product.
     * OUTPUT: void.
     * SIDE EFFECT: gỡ `product.thumbnail` + `product.gallery` rồi `delete()`.
     * =====================================================================
     */
    public function delete(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $product->detachAllMedia('thumbnail');
            $product->detachAllMedia('gallery');
            $this->resolveInventorySync()?->deleteByProduct((int) $product->id);
            $product->delete();
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách quan hệ eager-load chuẩn khi trả về ProductResource.
     * =====================================================================
     * INPUT: không. OUTPUT: array<int, string>.
     */
    public function detailRelations(): array
    {
        return [
            'slug',
            'categories',
            'tags',
            'priceTiers',
            'variants.priceTiers',
            'thumbnailUsage.mediaAsset.media',
            'galleryUsages.mediaAsset.media',
            'seoMetadata',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ taxonomy, thumbnail, gallery và SEO metadata cho sản phẩm.
     * =====================================================================
     * INPUT: Product $product, array<string, mixed> $data.
     * OUTPUT: array{created_variant_ids: array<int, int>, deleted_variant_ids: array<int, int>}.
     */
    private function syncRelations(Product $product, array $data): array
    {
        $variantSyncResult = ['created_variant_ids' => [], 'deleted_variant_ids' => []];
        if (
            array_key_exists('categories', $data)
            || array_key_exists('new_categories', $data)
            || array_key_exists('tags', $data)
            || array_key_exists('new_tags', $data)
        ) {
            $product->syncTaxonomyWithNew([
                'categories'     => $data['categories'] ?? [],
                'new_categories' => $data['new_categories'] ?? [],
                'tags'           => $data['tags'] ?? [],
                'new_tags'       => $data['new_tags'] ?? [],
                'scope'          => 'product',
            ]);
        }

        if (array_key_exists('thumbnail_media_id', $data)) {
            if (! empty($data['thumbnail_media_id'])) {
                $product->setThumbnail((int) $data['thumbnail_media_id']);
            } else {
                $product->clearThumbnail();
            }
        }

        if (array_key_exists('gallery_media_ids', $data) && is_array($data['gallery_media_ids'])) {
            $ids = array_values(array_filter(array_map('intval', $data['gallery_media_ids']), static fn (int $id): bool => $id > 0));
            if ($ids === []) {
                $product->clearGallery();
            } else {
                $product->setGallery($ids);
            }
        }

        if (
            array_key_exists('seo', $data)
            && is_array($data['seo'])
            && interface_exists(SeoMetadataServiceContract::class)
            && app()->bound(SeoMetadataServiceContract::class)
        ) {
            app(SeoMetadataServiceContract::class)->sync($product, $data['seo']);
        }

        if (array_key_exists('has_variants', $data) && ! (bool) $data['has_variants']) {
            $variantSyncResult['deleted_variant_ids'] = $product->variants()->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $product->variants()->delete();
        } elseif (array_key_exists('variants', $data) && is_array($data['variants'])) {
            $variantSyncResult = $this->variantSyncService->sync($product, $data['variants']);

            // Khi sản phẩm dùng biến thể và giá cha đang = 0 (tab Giá bán bị disable), đồng bộ mức giá tham khảo tối thiểu từ biến thể.
            if ($product->has_variants && (float) $product->price <= 0) {
                $refVariant = $product->variants()->where('is_active', true)->orderBy('price')->first()
                    ?? $product->variants()->orderBy('sort_order')->first();
                if ($refVariant !== null) {
                    $product->update([
                        'price'         => (float) $refVariant->price,
                        'unit'          => (string) ($refVariant->unit ?: ($product->unit ?: 'cái')),
                        'min_order_qty' => max(1, (int) $refVariant->min_order_qty),
                    ]);
                }
            }
        }

        if (array_key_exists('price_tiers', $data)) {
            $this->variantSyncService->syncProductPriceTiers(
                $product,
                is_array($data['price_tiers']) ? $data['price_tiers'] : [],
            );
        }

        return $variantSyncResult;
    }

    /** Resolve `InventoryCatalogSyncContract` từ container khi module Tồn kho đang bật. */
    private function resolveInventorySync(): ?InventoryCatalogSyncContract
    {
        if ($this->inventorySync !== null) {
            return $this->inventorySync;
        }

        if (interface_exists(InventoryCatalogSyncContract::class) && app()->bound(InventoryCatalogSyncContract::class)) {
            return app(InventoryCatalogSyncContract::class);
        }

        return null;
    }
}
