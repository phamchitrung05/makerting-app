<?php

namespace Modules\Product\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Product\Http\Requests\StoreProductRequest;
use Modules\Product\Http\Requests\UpdateProductRequest;
use Modules\Product\Http\Resources\ProductResource;
use Modules\Product\Models\Product;
use Modules\Product\Services\ProductService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD API cho module Product.
 * =====================================================================
 *
 * Cung cấp các endpoint quản trị sản phẩm dưới prefix `/v1/admin/product`:
 * - GET    /products/options  : trả `statuses` và `categories` thuộc scope `product`.
 * - GET    /products          : danh sách phân trang kèm tìm kiếm, lọc và KPI `status_counts`.
 * - POST   /products          : tạo sản phẩm mới (HTTP 201).
 * - GET    /products/{id}     : chi tiết sản phẩm.
 * - PUT    /products/{id}     : cập nhật thông tin sản phẩm.
 * - DELETE /products/{id}     : xóa mềm sản phẩm (HTTP 204).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / index() / store() / show() / update() / destroy().
 * =====================================================================
 */
class ProductController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'sku',
        'price',
        'status',
        'is_featured',
        'sort_order',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly ProductService $productService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả các lựa chọn cấu hình sản phẩm (trạng thái, danh mục).
     * =====================================================================
     * INPUT: không. OUTPUT: JsonResponse 200. SIDE EFFECT: chỉ đọc DB.
     * =====================================================================
     */
    public function options(): JsonResponse
    {
        return BaseResponse::success(
            $this->productService->options(),
            'Lấy cấu hình tùy chọn sản phẩm thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách sản phẩm phân trang kèm bộ lọc và thống kê KPI.
     * =====================================================================
     * INPUT: Request $request (`search`, `status`, `category_id`, `is_featured`,
     *        `page`, `itemsPerPage`, `sortBy`, `sortDesc`).
     * OUTPUT: JsonResponse 200 `{ items, itemsLength, status_counts }`.
     * SIDE EFFECT: chỉ đọc DB (eager load tránh N+1).
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('itemsPerPage', (int) config('product.per_page', 15)), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        $query = Product::query()
            ->with(['slug', 'categories', 'tags', 'variants', 'thumbnailUsage.mediaAsset.media', 'galleryUsages.mediaAsset.media'])
            ->search($request->string('search')->toString())
            ->status($request->query('status'))
            ->category($request->filled('category_id') ? (int) $request->query('category_id') : null);

        $featuredParam = $request->query('is_featured');
        if ($featuredParam !== null && $featuredParam !== '') {
            $parsedFeatured = filter_var($featuredParam, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsedFeatured !== null) {
                $query->featured($parsedFeatured);
            }
        }

        $requestedSort = $request->string('sortBy', 'id')->toString();
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'id';
        $sortDir = filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        $paginator = $query
            ->orderBy($sortColumn, $sortDir)
            ->paginate($perPage, ['*'], 'page', $page);

        return BaseResponse::success([
            'items'         => ProductResource::collection($paginator->items())->resolve($request),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $this->productService->statusCounts(),
        ], 'Lấy danh sách sản phẩm thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới một sản phẩm.
     * =====================================================================
     * INPUT: StoreProductRequest $request.
     * OUTPUT: JsonResponse 201 chứa `ProductResource`.
     * SIDE EFFECT: INSERT `products` và các bảng quan hệ.
     * =====================================================================
     */
    public function store(StoreProductRequest $request): JsonResponse
    {
        $product = $this->productService->create(
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::created(
            (new ProductResource($product))->resolve($request),
            'Tạo sản phẩm thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy chi tiết một sản phẩm theo ID.
     * =====================================================================
     * INPUT: Request $request, Product $product.
     * OUTPUT: JsonResponse 200 chứa `ProductResource`.
     * SIDE EFFECT: chỉ đọc DB.
     * =====================================================================
     */
    public function show(Request $request, Product $product): JsonResponse
    {
        $product->loadMissing($this->productService->detailRelations());

        return BaseResponse::success(
            (new ProductResource($product))->resolve($request),
            'Lấy chi tiết sản phẩm thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật thông tin một sản phẩm hiện có.
     * =====================================================================
     * INPUT: UpdateProductRequest $request, Product $product.
     * OUTPUT: JsonResponse 200 chứa `ProductResource`.
     * SIDE EFFECT: UPDATE `products` và quan hệ liên kết.
     * =====================================================================
     */
    public function update(UpdateProductRequest $request, Product $product): JsonResponse
    {
        $updated = $this->productService->update(
            $product,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new ProductResource($updated))->resolve($request),
            'Cập nhật sản phẩm thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm sản phẩm khỏi hệ thống.
     * =====================================================================
     * INPUT: Product $product.
     * OUTPUT: JsonResponse 204.
     * SIDE EFFECT: gỡ media usages và soft delete `products`.
     * =====================================================================
     */
    public function destroy(Product $product): JsonResponse
    {
        $this->productService->delete($product);

        return BaseResponse::noContent();
    }
}
