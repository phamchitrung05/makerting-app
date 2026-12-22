<?php

namespace Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Inventory\Http\Requests\BulkImportInventoryRequest;
use Modules\Inventory\Http\Requests\InventoryActionRequest;
use Modules\Inventory\Http\Resources\InventoryItemResource;
use Modules\Inventory\Http\Resources\InventoryMovementResource;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Services\InventoryService;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP điều phối API Tồn kho (`/api/v1/admin/inventory/items`).
 * =====================================================================
 */
class InventoryController extends Controller
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    public function options(): JsonResponse
    {
        return BaseResponse::success(
            $this->inventoryService->options(),
            'Lấy cấu hình tùy chọn tồn kho thành công',
        );
    }

    public function index(Request $request): JsonResponse
    {
        $productId = $request->filled('product_id') ? (int) $request->integer('product_id') : null;

        $paginator = $this->inventoryService->paginate(
            [
                'search'     => $request->string('search')->toString(),
                'status'     => $request->query('status'),
                'product_id' => $productId,
            ],
            [
                'page'      => (int) $request->integer('page', 1),
                'per_page'  => (int) $request->integer('itemsPerPage', (int) config('inventory.per_page', 15)),
                'sort_by'   => $request->string('sortBy', 'id')->toString(),
                'sort_desc' => filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN),
            ],
        );

        return BaseResponse::success([
            'items'          => InventoryItemResource::collection($paginator->items())->resolve($request),
            'itemsLength'    => $paginator->total(),
            'summary_counts' => $this->inventoryService->summaryCounts($productId),
        ], 'Lấy danh sách tồn kho thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    public function productsIndex(Request $request): JsonResponse
    {
        $paginator = $this->inventoryService->paginateProducts(
            [
                'search'       => $request->string('search')->toString(),
                'status'       => $request->query('status'),
                'category_id'  => $request->query('category_id'),
                'updated_from' => $request->query('updated_from'),
                'updated_to'   => $request->query('updated_to'),
            ],
            [
                'page'      => (int) $request->integer('page', 1),
                'per_page'  => (int) $request->integer('itemsPerPage', (int) config('inventory.per_page', 15)),
                'sort_by'   => $request->string('sortBy', 'product_id')->toString(),
                'sort_desc' => filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN),
            ],
        );

        return BaseResponse::success([
            'items'          => $paginator->items(),
            'itemsLength'    => $paginator->total(),
            'summary_counts' => $this->inventoryService->productSummaryCounts(),
        ], 'Lấy danh sách tồn kho theo sản phẩm thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    public function productShow(Request $request, Product $product): JsonResponse
    {
        $dateFrom = $request->filled('date_from') ? $request->string('date_from')->toString() : null;
        $dateTo = $request->filled('date_to') ? $request->string('date_to')->toString() : null;

        return BaseResponse::success(
            $this->inventoryService->productDetail($product, $dateFrom, $dateTo),
            'Lấy chi tiết tồn kho SKU theo sản phẩm thành công',
        );
    }

    public function movements(Request $request, InventoryItem $item): JsonResponse
    {
        $dateFrom = $request->filled('date_from') ? $request->string('date_from')->toString() : null;
        $dateTo = $request->filled('date_to') ? $request->string('date_to')->toString() : null;

        $paginator = $this->inventoryService->paginateMovements(
            $item,
            (int) $request->integer('itemsPerPage', 20),
            (int) $request->integer('page', 1),
            $dateFrom,
            $dateTo,
        );

        return BaseResponse::success([
            'item'        => (new InventoryItemResource($item))->resolve($request),
            'items'       => InventoryMovementResource::collection($paginator->items())->resolve($request),
            'itemsLength' => $paginator->total(),
        ], 'Lấy lịch sử biến động tồn kho thành công');
    }

    public function reservations(Request $request, InventoryItem $item): JsonResponse
    {
        $paginator = $this->inventoryService->paginateReservations(
            $item,
            (int) $request->integer('itemsPerPage', 20),
            (int) $request->integer('page', 1),
        );

        return BaseResponse::success([
            'item'        => (new InventoryItemResource($item))->resolve($request),
            'items'       => $paginator->items(),
            'itemsLength' => $paginator->total(),
        ], 'Lấy danh sách đơn hàng đang được cấp hàng từ SKU thành công');
    }

    public function importStock(InventoryActionRequest $request, InventoryItem $item): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->inventoryService->importStock(
            $item,
            (int) $data['quantity'],
            $data['note'] ?? null,
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new InventoryItemResource($updated))->resolve($request),
            'Đã nhập kho thành công',
        );
    }

    public function bulkImportStock(BulkImportInventoryRequest $request): JsonResponse
    {
        $data = $request->validated();
        $result = $this->inventoryService->bulkImportStock(
            $data['items'],
            $data['note'] ?? null,
            $request->user()?->id,
        );

        return BaseResponse::success([
            'items'          => InventoryItemResource::collection($result['items'])->resolve($request),
            'imported_count' => $result['imported_count'],
            'total_quantity' => $result['total_quantity'],
        ], "Đã nhập kho hàng loạt {$result['imported_count']} SKU thành công");
    }

    public function exportStock(InventoryActionRequest $request, InventoryItem $item): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->inventoryService->exportStock(
            $item,
            (int) $data['quantity'],
            $data['note'] ?? null,
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new InventoryItemResource($updated))->resolve($request),
            'Đã xuất kho thành công',
        );
    }

    public function adjustStock(InventoryActionRequest $request, InventoryItem $item): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->inventoryService->adjustStock(
            $item,
            (int) $data['on_hand_qty'],
            (string) $data['note'],
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new InventoryItemResource($updated))->resolve($request),
            'Đã kiểm kê điều chỉnh tồn kho thành công',
        );
    }

    public function updateThreshold(InventoryActionRequest $request, InventoryItem $item): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->inventoryService->updateThreshold(
            $item,
            (int) $data['low_stock_threshold'],
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new InventoryItemResource($updated))->resolve($request),
            'Đã cập nhật ngưỡng cảnh báo tồn kho',
        );
    }
}
