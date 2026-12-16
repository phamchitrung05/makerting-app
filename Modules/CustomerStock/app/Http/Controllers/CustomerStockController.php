<?php

namespace Modules\CustomerStock\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Http\Requests\AdjustCustomerStockRequest;
use Modules\CustomerStock\Http\Requests\UpdateCustomerStockNoteRequest;
use Modules\CustomerStock\Http\Resources\CustomerStockResource;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Services\CustomerStockService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP điều phối API Kho hàng ký gửi (`/api/v1/admin/customer-stock/stocks`).
 * =====================================================================
 *
 * Giữ vai trò mỏng nhận `FormRequest`/`Request`, gọi `CustomerStockService` và
 * trả JSON envelope qua `BaseResponse`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): trả tùy chọn trạng thái & loại biến động sổ cái.
 * - index(): danh sách phân trang, lọc theo khách/đơn/trạng thái/chỉ còn tồn và KPI.
 * - show(): chi tiết 1 lô ký gửi kèm lịch sử biến động sổ cái.
 * - adjust(): kiểm kê điều chỉnh tăng/giảm tồn kho.
 * - updateNote(): cập nhật ghi chú bảo quản của lô.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP request từ Admin SPA (`customerStockApi.js`).
 * - OUTPUT: JsonResponse chuẩn `BaseResponse`.
 * =====================================================================
 */
class CustomerStockController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'stock_code',
        'customer_name',
        'initial_qty',
        'delivered_qty',
        'remaining_qty',
        'status',
        'stocked_at',
        'last_dispatched_at',
        'created_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm `CustomerStockService` vào Controller.
     * =====================================================================
     *
     * INPUT: CustomerStockService $stockService.
     * OUTPUT: Instance controller.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly CustomerStockService $stockService,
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
     * `sortBy`, `sortDesc`, `page`, `itemsPerPage`. Eager-load `customer` & `order`.
     *
     * INPUT: Request $request.
     * OUTPUT: JsonResponse `{ items, itemsLength, summary_counts }` kèm `meta.pagination`.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('itemsPerPage', (int) config('customerstock.per_page', 15)), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        $customerId = $request->filled('customer_id') ? (int) $request->integer('customer_id') : null;
        $orderId = $request->filled('order_id') ? (int) $request->integer('order_id') : null;
        $onlyAvailable = filter_var($request->query('only_available', false), FILTER_VALIDATE_BOOLEAN);

        $query = CustomerStock::query()
            ->with($this->stockService->detailRelations(false))
            ->search($request->string('search')->toString())
            ->status($request->query('status'))
            ->forCustomer($customerId)
            ->forOrder($orderId)
            ->onlyAvailable($onlyAvailable);

        $requestedSort = $request->string('sortBy', 'id')->toString();
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'id';
        $sortDir = filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        if ($sortColumn === 'customer_name') {
            if (class_exists(Customer::class)) {
                $query->orderBy(
                    Customer::query()
                        ->select('name')
                        ->whereColumn('customers.id', 'customer_stocks.customer_id')
                        ->limit(1),
                    $sortDir,
                );
            } else {
                $query->orderBy('id', $sortDir);
            }
        } else {
            $query->orderBy($sortColumn, $sortDir);
        }

        $paginator = $query->paginate($perPage, ['*'], 'page', $page);

        return BaseResponse::success([
            'items'          => CustomerStockResource::collection($paginator->items())->resolve($request),
            'itemsLength'    => $paginator->total(),
            'summary_counts' => $this->stockService->summaryCounts($customerId, $orderId),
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
     * CHỨC NĂNG: Xem chi tiết 1 lô hàng ký gửi kèm lịch sử sổ cái biến động.
     * =====================================================================
     *
     * INPUT: Request $request, CustomerStock $stock.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Eager-load `customer`, `order`, `movements.creator`.
     * =====================================================================
     */
    public function show(Request $request, CustomerStock $stock): JsonResponse
    {
        $stock->loadMissing($this->stockService->detailRelations(true));

        return BaseResponse::success(
            (new CustomerStockResource($stock))->resolve($request),
            'Lấy chi tiết lô hàng ký gửi thành công',
        );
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực hiện kiểm kê điều chỉnh tăng/giảm số lượng tồn của lô.
     * =====================================================================
     *
     * INPUT: AdjustCustomerStockRequest $request, CustomerStock $stock.
     * OUTPUT: JsonResponse (`CustomerStockResource`).
     * SIDE EFFECT: Cập nhật `customer_stocks` và thêm dòng `adjustment` vào `customer_stock_movements`.
     * =====================================================================
     */
    public function adjust(AdjustCustomerStockRequest $request, CustomerStock $stock): JsonResponse
    {
        $validated = $request->validated();
        $updated = $this->stockService->adjust(
            $stock,
            (int) $validated['qty_delta'],
            (string) $validated['note'],
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new CustomerStockResource($updated))->resolve($request),
            'Đã kiểm kê điều chỉnh tồn kho ký gửi',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật ghi chú bảo quản / vị trí lưu kho cho lô ký gửi.
     * =====================================================================
     *
     * INPUT: UpdateCustomerStockNoteRequest $request, CustomerStock $stock.
     * OUTPUT: JsonResponse (`CustomerStockResource`).
     * SIDE EFFECT: Cập nhật `customer_stocks.note`.
     * =====================================================================
     */
    public function updateNote(UpdateCustomerStockNoteRequest $request, CustomerStock $stock): JsonResponse
    {
        $updated = $this->stockService->updateNote(
            $stock,
            $request->validated()['note'] ?? null,
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new CustomerStockResource($updated))->resolve($request),
            'Đã cập nhật ghi chú lô ký gửi',
        );
    }
}
