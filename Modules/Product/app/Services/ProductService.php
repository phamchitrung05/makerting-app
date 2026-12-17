<?php

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\InventoryCatalogSyncContract;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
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
            $attributes = $this->prepareAttributes($data, true, $userId);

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

            $attributes = $this->prepareAttributes($data, false, $userId);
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
            'variants',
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
            $variantSyncResult = $this->syncVariants($product, $data['variants']);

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

        return $variantSyncResult;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ danh sách biến thể (`product_variants`) của sản phẩm.
     * =====================================================================
     * INPUT: Product $product, array<int, array<string, mixed>> $rows.
     * OUTPUT: array{created_variant_ids: array<int, int>, deleted_variant_ids: array<int, int>}.
     * SIDE EFFECT: xóa biến thể không còn trong mảng, cập nhật hoặc tạo mới theo thứ tự `sort_order`.
     * =====================================================================
     */
    private function syncVariants(Product $product, array $rows): array
    {
        $existingIds = $product->variants()->pluck('id')->all();

        $keptIds = [];
        foreach ($rows as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if ($id > 0 && in_array($id, $existingIds, true)) {
                $keptIds[] = $id;
            }
        }

        $deletedVariantIds = array_values(array_map('intval', array_diff($existingIds, $keptIds)));

        // Xóa trước các biến thể bị gỡ bỏ (giải phóng SKU cũ trước khi cập nhật/thêm mới).
        if ($keptIds === []) {
            $product->variants()->delete();
        } else {
            $product->variants()->whereNotIn('id', $keptIds)->delete();
        }

        // Bảo đảm có duy nhất 1 biến thể mặc định nếu sản phẩm có biến thể.
        $hasExplicitDefault = false;
        foreach ($rows as $row) {
            if (! empty($row['is_default'])) {
                $hasExplicitDefault = true;
                break;
            }
        }

        // Tạm xóa SKU trên các dòng giữ lại để tránh đụng UNIQUE khi hoán đổi SKU giữa 2 biến thể cùng sản phẩm.
        if ($keptIds !== []) {
            ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereIn('id', $keptIds)
                ->update(['sku' => null]);
        }

        // Nạp lại map sau khi tạm xóa SKU để Eloquent nhận diện `sku` là dirty và ghi lại đầy đủ vào DB.
        $existingMap = $product->variants()->get()->keyBy('id');

        $defaultAssigned = false;
        $createdVariantIds = [];
        foreach (array_values($rows) as $index => $row) {
            $isDefault = $hasExplicitDefault
                ? (! $defaultAssigned && ! empty($row['is_default']))
                : ($index === 0);
            if ($isDefault) {
                $defaultAssigned = true;
            }

            $variantUnit = trim((string) ($row['unit'] ?? ''));

            $payload = [
                'name'             => trim((string) ($row['name'] ?? '')),
                'sku'              => $this->nullableTrim($row['sku'] ?? null),
                'price'            => max(0, (float) ($row['price'] ?? 0)),
                'compare_at_price' => (isset($row['compare_at_price']) && $row['compare_at_price'] !== '')
                    ? max(0, (float) $row['compare_at_price'])
                    : null,
                'unit'             => $variantUnit !== '' ? $variantUnit : ($product->unit ?: 'cái'),
                'min_order_qty'    => max(1, (int) ($row['min_order_qty'] ?? 1)),
                'is_default'       => $isDefault,
                'is_active'        => array_key_exists('is_active', $row) ? (bool) $row['is_active'] : true,
                'sort_order'       => $index,
            ];

            $variantId = isset($row['id']) ? (int) $row['id'] : 0;
            if ($variantId > 0 && $existingMap->has($variantId)) {
                /** @var ProductVariant $variant */
                $variant = $existingMap->get($variantId);
                // Biến thể đã tạo không cho sửa `stock_qty` ở Product; chỉ quản lý qua module Tồn kho.
                $variant->update($payload);
            } else {
                $payload['stock_qty'] = (isset($row['stock_qty']) && $row['stock_qty'] !== '')
                    ? max(0, (int) $row['stock_qty'])
                    : 0;
                $createdVariant = $product->variants()->create($payload);
                $createdVariantIds[] = (int) $createdVariant->id;
            }
        }

        return [
            'created_variant_ids' => $createdVariantIds,
            'deleted_variant_ids' => $deletedVariantIds,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa dữ liệu bảng `products` trước khi INSERT/UPDATE.
     * =====================================================================
     * INPUT: array<string, mixed> $data, bool $isCreate, ?int $userId.
     * OUTPUT: array<string, mixed>.
     */
    private function prepareAttributes(array $data, bool $isCreate, ?int $userId): array
    {
        $attributes = [];

        if ($isCreate || array_key_exists('name', $data)) {
            $attributes['name'] = trim((string) ($data['name'] ?? ''));
        }

        if ($isCreate || array_key_exists('sku', $data)) {
            $attributes['sku'] = $this->nullableTrim($data['sku'] ?? null);
        }

        if ($isCreate || array_key_exists('short_description', $data)) {
            $attributes['short_description'] = $this->nullableTrim($data['short_description'] ?? null);
        }

        if ($isCreate || array_key_exists('description', $data)) {
            $attributes['description'] = $this->nullableTrim($data['description'] ?? null);
        }

        if ($isCreate || array_key_exists('consultation_notes', $data)) {
            $attributes['consultation_notes'] = $this->nullableTrim($data['consultation_notes'] ?? null);
        }

        if ($isCreate || array_key_exists('specifications', $data)) {
            $attributes['specifications_json'] = $this->normalizeSpecifications($data['specifications'] ?? []);
        }

        if ($isCreate || array_key_exists('price', $data)) {
            $attributes['price'] = max(0, (float) ($data['price'] ?? 0));
        }

        if ($isCreate || array_key_exists('compare_at_price', $data)) {
            $rawCompare = $data['compare_at_price'] ?? null;
            $attributes['compare_at_price'] = ($rawCompare !== null && $rawCompare !== '')
                ? max(0, (float) $rawCompare)
                : null;
        }

        if ($isCreate || array_key_exists('unit', $data)) {
            $unit = trim((string) ($data['unit'] ?? ''));
            $attributes['unit'] = $unit !== '' ? $unit : 'cái';
        }

        if ($isCreate || array_key_exists('min_order_qty', $data)) {
            $attributes['min_order_qty'] = max(1, (int) ($data['min_order_qty'] ?? 1));
        }

        if ($isCreate) {
            $rawStock = $data['stock_qty'] ?? 0;
            $attributes['stock_qty'] = ($rawStock !== null && $rawStock !== '')
                ? max(0, (int) $rawStock)
                : 0;
        }

        if ($isCreate || array_key_exists('status', $data)) {
            $attributes['status'] = (string) ($data['status'] ?? ProductStatus::Active->value);
        }

        if ($isCreate || array_key_exists('has_variants', $data)) {
            $hasVariants = array_key_exists('has_variants', $data)
                ? (bool) $data['has_variants']
                : (! empty($data['variants']) && is_array($data['variants']));
            $attributes['has_variants'] = $hasVariants;
        }

        if ($isCreate || array_key_exists('is_featured', $data)) {
            $attributes['is_featured'] = (bool) ($data['is_featured'] ?? false);
        }

        if ($isCreate || array_key_exists('sort_order', $data)) {
            $attributes['sort_order'] = (int) ($data['sort_order'] ?? 0);
        }

        if ($userId !== null) {
            if ($isCreate) {
                $attributes['created_by'] = $userId;
            }
            $attributes['updated_by'] = $userId;
        }

        return $attributes;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách cặp thông số `{ label, value }`, loại bỏ dòng trống.
     * INPUT: mixed $specs. OUTPUT: array<int, array{label: string, value: string}>.
     */
    private function normalizeSpecifications(mixed $specs): array
    {
        if (! is_array($specs)) {
            return [];
        }

        $normalized = [];
        foreach ($specs as $row) {
            if (! is_array($row)) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));
            if ($label === '' && $value === '') {
                continue;
            }

            $normalized[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $normalized;
    }

    /**
     * CHỨC NĂNG: Cắt khoảng trắng hai đầu và trả `null` nếu chuỗi rỗng.
     * INPUT: mixed $value. OUTPUT: ?string.
     */
    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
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
