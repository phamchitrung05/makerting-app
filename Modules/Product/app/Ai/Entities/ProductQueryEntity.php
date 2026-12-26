<?php

namespace Modules\Product\Ai\Entities;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Services\ProductCatalogMatcherService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `product` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * Gom cả tra cứu danh sách sản phẩm lẫn xem chi tiết giới thiệu, quy cách,
 * lưu ý tư vấn, biến thể và media về 1 chuẩn duy nhất thay cho việc phải
 * gọi 2 tool rời (`product.search` + `product.get_detail`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `product.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): lọc sản phẩm (mặc định khóa `active`), hỗ trợ ID/SKU/slug/từ khóa.
 * - resolveEagerRelations() / applySort() / mapRow(): tối ưu eager-load, sắp xếp và ánh xạ bản ghi `Product`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách sản phẩm sạch (kèm `variants`/`categories`/`tags`/`gallery` nếu include).
 * =====================================================================
 */
class ProductQueryEntity implements QueryableEntityContract
{
    public const ENTITY_KEY = 'product';

    /** CHỨC NĂNG: Trả khóa entity 'product'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'product'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'product';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Sản phẩm & Dịch vụ';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu sản phẩm. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu danh sách hoặc chi tiết sản phẩm đang bán (tên, mã SKU, giá tham khảo, MOQ, bài giới thiệu, quy cách, lưu ý tư vấn và biến thể).';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`product.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'product.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường sản phẩm được phép đọc.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'                 => 'ID sản phẩm',
            'name'               => 'Tên sản phẩm',
            'sku'                => 'Mã SKU',
            'slug'               => 'Đường dẫn tĩnh',
            'short_description'  => 'Giới thiệu ngắn gọn',
            'description'        => 'Bài giới thiệu chi tiết sản phẩm',
            'consultation_notes' => 'Lưu ý tư vấn & báo giá cho khách',
            'specifications'     => 'Bảng thông số kỹ thuật / quy cách',
            'price'              => 'Giá bán tham khảo (VNĐ)',
            'compare_at_price'   => 'Giá niêm yết so sánh (VNĐ)',
            'price_tiers'        => 'Bảng giá theo khoảng số lượng (min_qty - max_qty -> đơn giá VNĐ; max_qty = null nghĩa là từ min_qty trở lên)',
            'unit'               => 'Đơn vị tính (cái, hộp...)',
            'min_order_qty'      => 'Số lượng đặt tối thiểu (MOQ)',
            'stock_qty'          => 'Số lượng tồn kho (null = sản xuất theo đơn)',
            'status'             => 'Trạng thái bán (active, draft, inactive)',
            'has_variants'       => 'Có biến thể kích thước/chất liệu hay không',
            'is_featured'        => 'Sản phẩm nổi bật',
            'thumbnail_url'      => 'URL ảnh đại diện',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không truyền `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'name',
            'sku',
            'slug',
            'short_description',
            'price',
            'price_tiers',
            'unit',
            'min_order_qty',
            'has_variants',
            'thumbnail_url',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa bộ lọc hợp lệ cho sản phẩm.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'status'        => 'Lọc trạng thái sản phẩm (mặc định khóa active; chỉ đọc draft/inactive/all khi ngữ cảnh cho phép)',
            'category_id'   => 'Lọc theo ID danh mục sản phẩm',
            'featured_only' => 'Đặt true để chỉ lấy sản phẩm nổi bật',
            'sku'           => 'Lọc chính xác theo mã SKU',
            'slug'          => 'Lọc chính xác theo slug',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các quan hệ `includes` hỗ trợ (`variants`, `categories`, `tags`, `gallery`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'variants'   => 'Danh sách biến thể đang mở bán kèm giá, SKU và dịch vụ đi kèm (`available_services`)',
            'services'   => 'Danh sách dịch vụ đi kèm áp dụng cho sản phẩm (kèm `product_service_id` và đơn giá)',
            'categories' => 'Tên các danh mục của sản phẩm',
            'tags'       => 'Danh sách thẻ từ khóa sản phẩm',
            'gallery'    => 'Danh sách URL ảnh thư viện sản phẩm',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'price', 'sort_order', 'is_featured', 'created_at'];
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn sản phẩm (khóa cứng `active` trừ khi context bật `allow_inactive_products`).
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $eager = $this->resolveEagerRelations($request);
        $query = Product::query()->with($eager);

        // Mặc định khóa chặt ở sản phẩm đang bán (`active`) để ngăn AI tư vấn báo nhầm hàng nháp/ngưng bán
        // kể cả khi bị prompt injection truyền status=draft hoặc all. Chỉ nới lỏng khi context nội bộ cấp cờ tường minh.
        $allowInactive = (bool) ($request->context?->variable('allow_inactive_products', false) ?? false);
        $statusFilter = trim((string) $request->filter('status', ProductStatus::Active->value));
        if (! $allowInactive) {
            $query->where('status', ProductStatus::Active->value);
        } elseif ($statusFilter !== '' && $statusFilter !== 'all') {
            $query->where('status', $statusFilter);
        }

        $useRankedFallback = false;
        $keyword = null;

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $code = trim($request->code);
            $query->where(static function (Builder $sub) use ($code): void {
                $sub->where('sku', $code)
                    ->orWhereHas('slug', static fn (Builder $sq) => $sq->where('slug', $code));
            });
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $keyword = trim($request->keyword);
                $useRankedFallback = true;
            }

            $categoryId = (int) $request->filter('category_id', 0);
            if ($categoryId > 0) {
                $query->category($categoryId);
            }

            $featured = filter_var($request->filter('featured_only'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($featured === true) {
                $query->featured(true);
            }

            if ($sku = trim((string) $request->filter('sku', ''))) {
                $query->where('sku', $sku);
            }

            if ($slug = trim((string) $request->filter('slug', ''))) {
                $query->whereHas('slug', static fn (Builder $sq) => $sq->where('slug', $slug));
            }
        }

        $includeServices = $request->hasInclude('services') || $request->hasInclude('variants');
        $serviceCatalog = [];
        if ($includeServices && interface_exists(ProductServiceDirectoryContract::class) && app()->bound(ProductServiceDirectoryContract::class)) {
            $serviceCatalog = app(ProductServiceDirectoryContract::class)->serviceOptions(true);
        }

        if ($useRankedFallback && $keyword !== null) {
            $baseForRanking = clone $query;
            $strictCheck = (clone $query)->search($keyword);
            $this->applySort($strictCheck, $request->sort);
            $products = $strictCheck->limit(max(1, $request->limit))->get();

            if ($products->isEmpty()) {
                $products = app(ProductCatalogMatcherService::class)
                    ->searchRanked($baseForRanking, $keyword, max(1, $request->limit));
                if ($eager !== [] && $products->isNotEmpty()) {
                    $products = $products instanceof EloquentCollection
                        ? $products
                        : new EloquentCollection($products->all());
                    $products->loadMissing($eager);
                }
            }
        } else {
            $this->applySort($query, $request->sort);
            $products = $query
                ->limit(max(1, $request->limit))
                ->get();
        }

        return $products
            ->map(fn (Product $product): array => $this->mapRow($product, $request, $serviceCatalog))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Xác định đúng danh sách quan hệ cần eager-load dựa trên `fields` và `includes` để tránh N+1.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<string|callable>.
     *
     * @return list<string|callable>
     */
    protected function resolveEagerRelations(QueryEntityRequestDto $request): array
    {
        $relations = [];

        if (in_array('slug', $request->fields, true)) {
            $relations[] = 'slug';
        }
        if (in_array('thumbnail_url', $request->fields, true)) {
            $relations[] = 'thumbnailUsage.mediaAsset.media';
        }
        if (in_array('price_tiers', $request->fields, true)) {
            $relations[] = 'priceTiers';
        }
        if ($request->hasInclude('variants')) {
            $relations['variants'] = static fn ($q) => $q->where('is_active', true)->with('priceTiers')->orderBy('sort_order');
        }
        if ($request->hasInclude('categories') || $request->hasInclude('services') || $request->hasInclude('variants')) {
            $relations[] = 'categories';
        }
        if ($request->hasInclude('tags')) {
            $relations[] = 'tags';
        }
        if ($request->hasInclude('gallery')) {
            $relations[] = 'galleryUsages.mediaAsset.media';
        }

        return $relations;
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder sản phẩm (mặc định ưu tiên nổi bật, `sort_order`, `id DESC`).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->orderByDesc('is_featured')->orderBy('sort_order')->latest('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }

    /**
     * CHỨC NĂNG: Ánh xạ bản ghi `Product` sang mảng kết quả theo `$request->fields` và các `includes` đã chọn.
     * INPUT: Product $product, QueryEntityRequestDto $request. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    /**
     * @param  list<array<string, mixed>>  $serviceCatalog
     * @return array<string, mixed>
     */
    protected function mapRow(Product $product, QueryEntityRequestDto $request, array $serviceCatalog = []): array
    {
        $fields = array_flip($request->fields);
        $row = [];

        $directMap = [
            'id'                 => (int) $product->id,
            'name'               => $product->name,
            'sku'                => $product->sku,
            'short_description'  => $product->short_description,
            'description'        => $product->description,
            'consultation_notes' => $product->consultation_notes,
            'specifications'     => $product->specifications_json ?? [],
            'price'              => (float) $product->price,
            'compare_at_price'   => $product->compare_at_price !== null ? (float) $product->compare_at_price : null,
            'unit'               => $product->unit,
            'min_order_qty'      => (int) $product->min_order_qty,
            'stock_qty'          => $product->stock_qty,
            'status'             => $product->status,
            'has_variants'       => (bool) $product->has_variants,
            'is_featured'        => (bool) $product->is_featured,
        ];

        foreach ($directMap as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        if (isset($fields['price_tiers'])) {
            $row['price_tiers'] = $product->priceTiers->map(static fn ($t): array => [
                'min_qty' => (int) $t->min_qty,
                'max_qty' => $t->max_qty !== null ? (int) $t->max_qty : null,
                'price'   => (float) $t->price,
                'note'    => $t->note,
            ])->values()->all();
        }
        if (isset($fields['slug'])) {
            $row['slug'] = $product->slug?->slug;
        }
        if (isset($fields['thumbnail_url'])) {
            $row['thumbnail_url'] = $product->thumbnailUrl('thumb') ?? $product->thumbnailUrl();
        }
        if ($request->hasInclude('variants')) {
            $row['variants'] = $product->variants->map(static fn ($v): array => [
                'id'               => (int) $v->id,
                'name'             => $v->name,
                'sku'              => $v->sku,
                'price'            => (float) $v->price,
                'compare_at_price' => $v->compare_at_price !== null ? (float) $v->compare_at_price : null,
                'unit'             => (string) ($v->unit ?: ($product->unit ?: 'cái')),
                'min_order_qty'    => (int) $v->min_order_qty,
                'stock_qty'        => $v->stock_qty,
                'is_default'       => (bool) $v->is_default,
                'price_tiers'      => ($v->relationLoaded('priceTiers') ? $v->priceTiers : collect())
                    ->map(static fn ($t): array => [
                        'min_qty' => (int) $t->min_qty,
                        'max_qty' => $t->max_qty !== null ? (int) $t->max_qty : null,
                        'price'   => (float) $t->price,
                        'note'    => $t->note,
                    ])->values()->all(),
            ])->values()->all();
        }
        if (($request->hasInclude('services') || $request->hasInclude('variants')) && $serviceCatalog !== []) {
            $productCatIds = $product->relationLoaded('categories')
                ? $product->categories->pluck('id')->map(static fn ($id): int => (int) $id)->all()
                : [];

            $matchedServices = [];
            foreach ($serviceCatalog as $svc) {
                $svcCatIds = array_map('intval', $svc['category_ids'] ?? []);
                if ($svcCatIds === [] || array_intersect($productCatIds, $svcCatIds) !== []) {
                    $matchedServices[] = [
                        'product_service_id' => (int) $svc['id'],
                        'name'               => (string) $svc['name'],
                        'price'              => (float) ($svc['price'] ?? 0),
                    ];
                }
            }
            $row['available_services'] = $matchedServices;
        }
        if ($request->hasInclude('categories')) {
            $row['categories'] = $product->categories->pluck('name')->values()->all();
        }
        if ($request->hasInclude('tags')) {
            $row['tags'] = $product->tags->pluck('name')->values()->all();
        }
        if ($request->hasInclude('gallery')) {
            $row['gallery'] = $product->galleryUrls();
        }

        return $row;
    }
}
