<?php

namespace Modules\Product\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Product\Http\Requests\StoreProductServiceItemRequest;
use Modules\Product\Http\Requests\UpdateProductServiceItemRequest;
use Modules\Product\Http\Resources\ProductServiceItemResource;
use Modules\Product\Models\ProductServiceItem;
use Modules\Product\Services\ProductServiceItemService;
use Modules\Product\Tables\ProductServiceTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD API cho Danh mục Dịch vụ sản phẩm (`/v1/admin/product/services`).
 * =====================================================================
 */
class ProductServiceController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'name',
        'price',
        'is_active',
        'sort_order',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly ProductServiceItemService $serviceManager,
    ) {}

    /** CHỨC NĂNG: Trả danh sách danh mục sản phẩm đang bật để chọn làm "Danh mục áp dụng". */
    public function options(): JsonResponse
    {
        return BaseResponse::success(
            $this->serviceManager->options(),
            'Lấy cấu hình tùy chọn dịch vụ thành công',
        );
    }

    /** CHỨC NĂNG: Lấy danh sách dịch vụ phân trang kèm bộ lọc và thống kê KPI. */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('itemsPerPage', (int) config('product.per_page', 15)), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        $query = ProductServiceItem::query()
            ->with(['categories'])
            ->search($request->string('search')->toString());

        (new ProductServiceTableSchemaProvider())->applyFilters($query, $request);

        $requestedSort = $request->string('sortBy', 'sort_order')->toString();
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'sort_order';
        $sortDir = filter_var($request->query('sortDesc', false), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        $paginator = $query
            ->orderBy($sortColumn, $sortDir)
            ->orderBy('id', 'desc')
            ->paginate($perPage, ['*'], 'page', $page);

        return BaseResponse::success([
            'items'       => ProductServiceItemResource::collection($paginator->items())->resolve($request),
            'itemsLength' => $paginator->total(),
            'stats'       => $this->serviceManager->stats(),
        ], 'Lấy danh sách dịch vụ thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /** CHỨC NĂNG: Tạo mới loại hình dịch vụ (HTTP 201). */
    public function store(StoreProductServiceItemRequest $request): JsonResponse
    {
        $created = $this->serviceManager->create(
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::created(
            (new ProductServiceItemResource($created))->resolve($request),
            'Tạo dịch vụ mới thành công',
        );
    }

    /** CHỨC NĂNG: Lấy chi tiết một loại hình dịch vụ. */
    public function show(Request $request, ProductServiceItem $service): JsonResponse
    {
        $service->loadMissing(['categories']);

        return BaseResponse::success(
            (new ProductServiceItemResource($service))->resolve($request),
            'Lấy chi tiết dịch vụ thành công',
        );
    }

    /** CHỨC NĂNG: Cập nhật loại hình dịch vụ. */
    public function update(UpdateProductServiceItemRequest $request, ProductServiceItem $service): JsonResponse
    {
        $updated = $this->serviceManager->update(
            $service,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new ProductServiceItemResource($updated))->resolve($request),
            'Cập nhật dịch vụ thành công',
        );
    }

    /** CHỨC NĂNG: Xóa mềm loại hình dịch vụ (HTTP 204). */
    public function destroy(ProductServiceItem $service): JsonResponse
    {
        $this->serviceManager->delete($service);

        return BaseResponse::noContent();
    }
}
