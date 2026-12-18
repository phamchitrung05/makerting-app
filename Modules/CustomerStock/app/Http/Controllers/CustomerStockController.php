<?php

namespace Modules\CustomerStock\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\CustomerStock\Http\Resources\CustomerStockResource;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Services\CustomerStockOrderGroupService;
use Modules\CustomerStock\Services\CustomerStockService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP điều phối API Kho hàng ký gửi (`/api/v1/admin/customer-stock/stocks`).
 * =====================================================================
 *
 * Giữ vai trò mỏng nhận `Request`, gọi `CustomerStockService` /
 * `CustomerStockOrderGroupService` và trả JSON envelope qua `BaseResponse`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): trả tùy chọn trạng thái & loại biến động.
 * - index(): danh sách phân trang (lẻ hoặc `group_by=order`), lọc và KPI.
 * - dispatchContext(): tổng hợp ngữ cảnh xuất hàng theo đơn ký gửi.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP request từ Admin SPA (`customerStockApi.js`).
 * - OUTPUT: JsonResponse chuẩn `BaseResponse`.
 * =====================================================================
 */
class CustomerStockController extends Controller
{
    public function __construct(
        private readonly CustomerStockService $stockService,
        private readonly CustomerStockOrderGroupService $orderGroupService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình dropdown trạng thái kho và loại biến động cho UI.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): JsonResponse
    {
        return BaseResponse::success(
            $this->stockService->options(),
            'Lấy cấu hình tùy chọn kho ký gửi thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách phân trang, lọc và thống kê KPI kho ký gửi.
     * =====================================================================
     *
     * Hỗ trợ query: `search`, `status`, `customer_id`, `order_id`, `only_available`,
     * `group_by`, `sortBy`, `sortDesc`, `page`, `itemsPerPage`.
     *
     * INPUT: Request $request.
     * OUTPUT: JsonResponse `{ items, itemsLength, summary_counts }` kèm `meta.pagination`.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $customerId = $request->filled('customer_id') ? (int) $request->integer('customer_id') : null;
        $orderId = $request->filled('order_id') ? (int) $request->integer('order_id') : null;

        $filters = [
            'search'         => $request->string('search')->toString(),
            'status'         => $request->query('status'),
            'customer_id'    => $customerId,
            'order_id'       => $orderId,
            'only_available' => filter_var($request->query('only_available', false), FILTER_VALIDATE_BOOLEAN),
            'stocked_from'   => $request->query('stocked_from'),
            'stocked_to'     => $request->query('stocked_to'),
        ];

        $pagination = [
            'page'      => (int) $request->integer('page', 1),
            'per_page'  => (int) $request->integer('itemsPerPage', (int) config('customerstock.per_page', 15)),
            'sort_by'   => $request->string('sortBy', 'id')->toString(),
            'sort_desc' => filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN),
        ];

        if ($request->query('group_by') === 'order') {
            $grouped = $this->orderGroupService->paginateGroupedByOrder($filters, $pagination);
            $paginator = $grouped['paginator'];

            $items = array_map(function (array $group) use ($request): array {
                $primaryData = (new CustomerStockResource($group['primary']))->resolve($request);
                $nestedItems = CustomerStockResource::collection($group['lots'])->resolve($request);

                return array_merge($primaryData, $group['totals'], [
                    'items' => $nestedItems,
                ]);
            }, $grouped['groups']);

            $summaryCounts = $this->orderGroupService->summaryCountsGroupedByOrder($customerId, $orderId);
        } else {
            $paginator = $this->stockService->paginate($filters, $pagination);
            $items = CustomerStockResource::collection($paginator->items())->resolve($request);
            $summaryCounts = $this->stockService->summaryCounts($customerId, $orderId);
        }

        return BaseResponse::success([
            'items'          => $items,
            'itemsLength'    => $paginator->total(),
            'summary_counts' => $summaryCounts,
        ], 'Lấy danh sách kho hàng ký gửi thành công', [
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
     * CHỨC NĂNG: Trả ngữ cảnh đầy đủ cho dialog Xuất hàng cho khách (tồn kho, đơn giá, phí DV).
     * =====================================================================
     *
     * INPUT: CustomerStock $stock.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function dispatchContext(CustomerStock $stock): JsonResponse
    {
        return BaseResponse::success(
            $this->stockService->dispatchContext($stock),
            'Lấy thông tin xuất hàng cho khách thành công',
        );
    }
}
