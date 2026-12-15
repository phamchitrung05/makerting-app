<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Models\Customer;
use Modules\Order\Http\Requests\StoreOrderRequest;
use Modules\Order\Http\Requests\UpdateOrderRequest;
use Modules\Order\Http\Requests\UpdateOrderStatusRequest;
use Modules\Order\Http\Resources\OrderResource;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD & Lookup API cho module Order.
 * =====================================================================
 *
 * Prefix `/api/v1/admin/order/orders`:
 * - GET    /options           : trạng thái đơn, thanh toán, phương thức, nguồn đơn.
 * - GET    /lookup-customers  : tìm nhanh khách hàng CRM khi tạo đơn.
 * - GET    /lookup-products   : tìm nhanh sản phẩm + biến thể khi lên đơn.
 * - GET    /                  : danh sách phân trang, lọc, KPI trạng thái & doanh thu.
 * - POST   /                  : tạo đơn hàng mới (HTTP 201).
 * - GET    /{order}           : chi tiết đơn hàng.
 * - PUT    /{order}           : cập nhật thông tin và hạng mục đơn hàng.
 * - PATCH  /{order}/status    : cập nhật nhanh trạng thái đơn / thanh toán.
 * - DELETE /{order}           : xóa mềm đơn hàng (HTTP 204).
 * =====================================================================
 */
class OrderController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'order_code',
        'customer_name',
        'total_amount',
        'status',
        'payment_status',
        'expected_delivery_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    public function options(): JsonResponse
    {
        return BaseResponse::success(
            $this->orderService->options(),
            'Lấy cấu hình tùy chọn đơn hàng thành công',
        );
    }

    public function lookupCustomers(Request $request): JsonResponse
    {
        $rawIds = $request->query('ids');
        $ids = is_array($rawIds)
            ? array_map('intval', $rawIds)
            : array_filter(array_map('intval', explode(',', (string) ($rawIds ?? ''))));

        $items = $this->orderService->lookupCustomers(
            $request->string('search')->toString(),
            (int) $request->integer('limit', 15),
            $ids,
        );

        return BaseResponse::success(['items' => $items], 'Tra cứu khách hàng thành công');
    }

    public function lookupProducts(Request $request): JsonResponse
    {
        $rawIds = $request->query('ids');
        $ids = is_array($rawIds)
            ? array_map('intval', $rawIds)
            : array_filter(array_map('intval', explode(',', (string) ($rawIds ?? ''))));

        $items = $this->orderService->lookupProducts(
            $request->string('search')->toString(),
            (int) $request->integer('limit', 15),
            $ids,
        );

        return BaseResponse::success(['items' => $items], 'Tra cứu sản phẩm thành công');
    }

    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('itemsPerPage', (int) config('order.per_page', 15)), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        $query = Order::query()
            ->with(class_exists(Customer::class) ? ['customer', 'items'] : ['items'])
            ->search($request->string('search')->toString())
            ->status($request->query('status'))
            ->paymentStatus($request->query('payment_status'))
            ->source($request->query('source'))
            ->orderType($request->query('order_type'));

        $requestedSort = $request->string('sortBy', 'id')->toString();
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'id';
        $sortDir = filter_var($request->query('sortDesc', true), FILTER_VALIDATE_BOOLEAN) ? 'desc' : 'asc';

        if ($sortColumn === 'customer_name') {
            if (class_exists(Customer::class)) {
                $query->orderBy(
                    Customer::query()
                        ->select('name')
                        ->whereColumn('customers.id', 'orders.customer_id')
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
            'items'         => OrderResource::collection($paginator->items())->resolve($request),
            'itemsLength'   => $paginator->total(),
            'status_counts' => $this->orderService->statusCounts(),
        ], 'Lấy danh sách đơn hàng thành công', [
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    public function store(StoreOrderRequest $request): JsonResponse
    {
        $order = $this->orderService->create(
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::created(
            (new OrderResource($order))->resolve($request),
            'Tạo đơn hàng thành công',
        );
    }

    public function show(Request $request, Order $order): JsonResponse
    {
        $order->loadMissing($this->orderService->detailRelations());

        return BaseResponse::success(
            (new OrderResource($order))->resolve($request),
            'Lấy chi tiết đơn hàng thành công',
        );
    }

    public function update(UpdateOrderRequest $request, Order $order): JsonResponse
    {
        $updated = $this->orderService->update(
            $order,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new OrderResource($updated))->resolve($request),
            'Cập nhật đơn hàng thành công',
        );
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): JsonResponse
    {
        $updated = $this->orderService->updateStatus(
            $order,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new OrderResource($updated))->resolve($request),
            'Cập nhật trạng thái đơn hàng thành công',
        );
    }

    public function destroy(Order $order): JsonResponse
    {
        $this->orderService->delete($order);

        return BaseResponse::noContent();
    }
}
