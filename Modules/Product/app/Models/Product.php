<?php

namespace Modules\Product\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Traits\HasSlug;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Media\Traits\HasGallery;
use Modules\Media\Traits\HasThumbnail;
use Modules\Product\Database\Factories\ProductFactory;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Services\ProductCatalogMatcherService;
use Modules\Seo\Traits\HasSeoMeta;
use Modules\Taxonomy\Traits\HasTaxonomy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `products`.
 * =====================================================================
 *
 * Đại diện cho mỗi sản phẩm/dịch vụ trong hệ thống, tích hợp đầy đủ các
 * trait dùng chung của kiến trúc 4 tầng:
 * - `HasSlug` (`$slugSource = 'name'`): sinh và lưu slug duy nhất trong `slugs`.
 * - `HasTaxonomy` (`$taxonomyScope = 'product'`): phân loại Danh mục & Thẻ.
 * - `HasThumbnail` (`'product.thumbnail'`) & `HasGallery` (`'product.gallery'`):
 *   quản lý ảnh đại diện và bộ sưu tập ảnh trưng bày qua `media_asset_usages`.
 * - `HasSeoMeta`: lưu đè thẻ SEO/OpenGraph/Canonical trên `seo_metadata`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - newFactory(): trỏ tới `ProductFactory`.
 * - casts(): ép kiểu giá, số lượng, `is_featured`, `specifications_json`.
 * - scopeSearch(): tìm nhanh theo `name`, `sku`, `short_description`, `description`.
 * - scopeStatus() / scopeActive() / scopeFeatured() / scopeCategory(): các bộ lọc chuẩn.
 * - thumbnailUsage() / galleryUsages(): quan hệ eager-load tránh N+1 query.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính dòng bảng `products` và quan hệ morph.
 * - OUTPUT: Model Eloquent hoàn chỉnh cho Controller/Service/AI Tools.
 * =====================================================================
 */
class Product extends Model
{
    use HasFactory;
    use HasGallery;
    use HasSeoMeta;
    use HasSlug;
    use HasTaxonomy;
    use HasThumbnail;
    use SoftDeletes;

    /** Cột nguồn tự sinh slug trong `HasSlug`. */
    protected string $slugSource = 'name';

    /** Scope phân loại mặc định trong `HasTaxonomy`. */
    protected string $taxonomyScope = 'product';

    /** Slot media đại diện (`HasThumbnail`). */
    protected string $thumbnailSlot = 'product.thumbnail';

    /** Slot bộ sưu tập media (`HasGallery`). */
    protected string $gallerySlot = 'product.gallery';

    /** Ánh xạ alias -> tên slot đầy đủ cho `HasMediaSlots`. */
    protected array $mediaSlots = [
        'thumbnail' => 'product.thumbnail',
        'gallery'   => 'product.gallery',
    ];

    protected $table = 'products';

    protected $fillable = [
        'name',
        'sku',
        'short_description',
        'description',
        'consultation_notes',
        'specifications_json',
        'price',
        'compare_at_price',
        'unit',
        'min_order_qty',
        'stock_qty',
        'status',
        'has_variants',
        'is_featured',
        'sort_order',
        'created_by',
        'updated_by',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Liên kết model với `ProductFactory` của module.
     * =====================================================================
     * INPUT: không. OUTPUT: ProductFactory. SIDE EFFECT: không.
     */
    protected static function newFactory(): ProductFactory
    {
        return ProductFactory::new();
    }

    /**
     * CHỨC NĂNG: Tự xóa cache danh mục sản phẩm rút gọn khi có thay đổi DB.
     */
    protected static function booted(): void
    {
        static::saved(static fn () => ProductCatalogMatcherService::forgetCache());
        static::deleted(static fn () => ProductCatalogMatcherService::forgetCache());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast cho các trường số, boolean và JSON quy cách.
     * =====================================================================
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     */
    protected function casts(): array
    {
        return [
            'specifications_json' => 'array',
            'price'               => 'float',
            'compare_at_price'    => 'float',
            'min_order_qty'       => 'integer',
            'stock_qty'           => 'integer',
            'has_variants'        => 'boolean',
            'is_featured'         => 'boolean',
            'sort_order'          => 'integer',
            'created_by'          => 'integer',
            'updated_by'          => 'integer',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc theo từ khóa (hỗ trợ tách nhiều token theo khoảng trắng,
     * mỗi token khớp trên `name`, `sku`, `short_description`, `description`,
     * `consultation_notes` hoặc `variants.name` / `variants.sku`).
     * =====================================================================
     * INPUT: Builder $query, ?string $term. OUTPUT: Builder.
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        $tokens = preg_split('/\s+/u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($tokens) || $tokens === []) {
            return $query;
        }

        // Giới hạn tối đa 6 token tránh query quá nặng khi AI truyền câu dài.
        $tokens = array_slice(array_values(array_unique($tokens)), 0, 6);

        return $query->where(function (Builder $outer) use ($tokens): void {
            foreach ($tokens as $token) {
                $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $token);
                $like = "%{$escaped}%";

                $outer->where(function (Builder $sub) use ($like): void {
                    $sub->where('name', 'like', $like)
                        ->orWhere('sku', 'like', $like)
                        ->orWhere('short_description', 'like', $like)
                        ->orWhere('description', 'like', $like)
                        ->orWhere('consultation_notes', 'like', $like)
                        ->orWhereHas('variants', static function (Builder $vq) use ($like): void {
                            $vq->where('sku', 'like', $like)
                                ->orWhere('name', 'like', $like);
                        });
                });
            }
        });
    }

    /**
     * CHỨC NĂNG: Lọc theo trạng thái `active` / `draft` / `inactive`.
     * INPUT: Builder $query, ?string $status. OUTPUT: Builder.
     */
    public function scopeStatus(Builder $query, ?string $status): Builder
    {
        $clean = trim((string) $status);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        return $query->where('status', $clean);
    }

    /**
     * CHỨC NĂNG: Chỉ lấy sản phẩm đang bán (`status = active`).
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', ProductStatus::Active->value);
    }

    /**
     * CHỨC NĂNG: Lọc sản phẩm theo cờ nổi bật `is_featured`.
     * INPUT: Builder $query, bool $featured. OUTPUT: Builder.
     */
    public function scopeFeatured(Builder $query, bool $featured = true): Builder
    {
        return $query->where('is_featured', $featured);
    }

    /**
     * CHỨC NĂNG: Lọc sản phẩm thuộc 1 danh mục cụ thể qua `HasTaxonomy`.
     * INPUT: Builder $query, ?int $categoryId. OUTPUT: Builder.
     */
    public function scopeCategory(Builder $query, ?int $categoryId): Builder
    {
        if (! $categoryId || $categoryId <= 0) {
            return $query;
        }

        return $query->whereHas('categories', static function (Builder $q) use ($categoryId): void {
            $q->where('categories.id', $categoryId);
        });
    }

    /**
     * CHỨC NĂNG: Danh sách biến thể của sản phẩm (sắp xếp theo `sort_order`, `id`).
     * INPUT: không. OUTPUT: HasMany<ProductVariant, Product>.
     */
    public function variants(): HasMany
    {
        return $this->hasMany(ProductVariant::class, 'product_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Các mốc giá theo số lượng của sản phẩm đơn lẻ (`product_variant_id IS NULL`).
     * INPUT: không. OUTPUT: HasMany<ProductPriceTier, Product>.
     */
    public function priceTiers(): HasMany
    {
        return $this->hasMany(ProductPriceTier::class, 'product_id')
            ->whereNull('product_variant_id')
            ->orderBy('min_qty')
            ->orderBy('id');
    }

    /**
     * CHỨC NĂNG: Liên kết 1-1 tới bản ghi usage ảnh đại diện (`product.thumbnail`).
     * INPUT: không. OUTPUT: MorphOne<MediaAssetUsage, Product>.
     */
    public function thumbnailUsage(): MorphOne
    {
        return $this->morphOne(MediaAssetUsage::class, 'linkable')
            ->where('slot', 'product.thumbnail')
            ->orderBy('sort_order');
    }

    /**
     * CHỨC NĂNG: Liên kết 1-N tới bộ sưu tập media (`product.gallery`).
     * INPUT: không. OUTPUT: MorphMany<MediaAssetUsage, Product>.
     */
    public function galleryUsages(): MorphMany
    {
        return $this->morphMany(MediaAssetUsage::class, 'linkable')
            ->where('slot', 'product.gallery')
            ->orderBy('sort_order');
    }

    /**
     * CHỨC NĂNG: Fallback mô tả ngắn cho `SeoMetadataService::descriptionFor()`.
     * INPUT: không. OUTPUT: ?string.
     */
    public function getSeoExcerptAttribute(): ?string
    {
        if ($this->short_description) {
            return $this->short_description;
        }

        return $this->description ? mb_substr(strip_tags($this->description), 0, 160) : null;
    }

    /**
     * CHỨC NĂNG: Đường dẫn Canonical chuẩn của Product (`/product/<slug>`) cho `SeoMetadataService`.
     * INPUT: không. OUTPUT: ?string.
     */
    public function seoCanonicalPath(): ?string
    {
        $slug = trim((string) ($this->slug?->slug ?? ''));

        return $slug !== '' ? "product/{$slug}" : null;
    }

    /**
     * CHỨC NĂNG: Sinh Schema.org JSON-LD `@type: Product` chuẩn Google Rich Results.
     * INPUT: ?string $canonical, ?string $imageUrl, ?string $description.
     * OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function toSeoSchemaOrg(?string $canonical = null, ?string $imageUrl = null, ?string $description = null): array
    {
        $availability = ($this->stock_qty === null || (int) $this->stock_qty > 0)
            ? 'https://schema.org/InStock'
            : 'https://schema.org/OutOfStock';

        return array_filter([
            '@context'    => 'https://schema.org',
            '@type'       => 'Product',
            'name'        => $this->name,
            'sku'         => $this->sku ?: null,
            'description' => $description ?: $this->seo_excerpt,
            'image'       => $imageUrl ? [$imageUrl] : null,
            'url'         => $canonical ?: null,
            'offers'      => [
                '@type'         => 'Offer',
                'priceCurrency' => 'VND',
                'price'         => (float) $this->price,
                'availability'  => $availability,
            ],
        ], static fn ($value): bool => $value !== null && $value !== '');
    }
}
