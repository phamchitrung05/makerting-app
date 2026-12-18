<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Models\Customer;
use Modules\Order\Http\Requests\StoreOrderRequest;
use Modules\Order\Http\Requests\UpdateOrderRequest;
use Modules\Order\Http\Requests\UpdateOrderStatusRequest;
use Modules\Order\Http\Resources\OrderResource;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderPrintDocumentService;
use Modules\Order\Services\OrderService;
use Modules\Order\Tables\OrderTableSchemaProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller CRUD & Lookup API cho module Order.
 * =====================================================================
 *
 * Điều phối HTTP mỏng cho prefix `/api/v1/admin/order/orders`:
 * nhận `FormRequest`, ủy quyền sang `OrderService` và trả `BaseResponse`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(OrderService $orderService): tiêm `OrderService`.
 * - options() / lookupShipping() / lookupCustomers() / lookupProducts(): metadata & tra cứu cho form.
 * - index() / store() / show() / update() / updateStatus() / destroy(): CRUD & cập nhật trạng thái đơn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request / `FormRequest` đã validate và route model binding `Order`.
 * - OUTPUT: `JsonResponse` chuẩn `BaseResponse` kèm `OrderResource`.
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm `OrderService` xử lý nghiệp vụ đơn hàng.
     * =====================================================================
     *
     * INPUT: OrderService $orderService.
     * OUTPUT: Instance `OrderController`.
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly OrderService $orderService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình tùy chọn dropdown (trạng thái, thanh toán, loại đơn) cho UI.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Không có.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
    public function options(): JsonResponse
    {
        return BaseResponse::success(
            $this->orderService->options(),
            'Lấy cấu hình tùy chọn đơn hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu danh mục phương thức vận chuyển & tài xế cho form Order.
     * =====================================================================
     */
    public function lookupShipping(Request $request): JsonResponse
    {
        $methodId = $request->integer('shipping_method_id') ?: null;

        return BaseResponse::success(
            $this->orderService->lookupShipping($methodId),
            'Tra cứu danh mục vận chuyển thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu nhanh khách hàng CRM khi tạo/sửa đơn hàng.
     * =====================================================================
     *
     * INPUT: Request $request (`search`, `limit`, `ids`).
     * OUTPUT: JsonResponse (`data.items`).
     * SIDE EFFECT: Chỉ đọc bảng `customers`.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu nhanh sản phẩm + biến thể kèm tồn kho SKU.
     * =====================================================================
     *
     * INPUT: Request $request (`search`, `limit`, `ids`).
     * OUTPUT: JsonResponse (`data.items`).
     * SIDE EFFECT: Chỉ đọc bảng `products` và `product_variants`.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đơn hàng phân trang, lọc, sắp xếp và KPI tổng hợp.
     * =====================================================================
     *
     * INPUT: Request $request (`page`, `itemsPerPage`, `search`, `status`, `payment_status`, `source`, `order_type`, `sortBy`, `sortDesc`).
     * OUTPUT: JsonResponse (`data.items`, `data.itemsLength`, `data.status_counts`, `meta.pagination`).
     * SIDE EFFECT: Eager-load `items`, `customer`, `shipments` để tránh N+1 query.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = min(max((int) $request->integer('itemsPerPage', (int) config('order.per_page', 15)), 1), 100);
        $page = max((int) $request->integer('page', 1), 1);

        $relations = ['items'];
        if (class_exists(Customer::class)) {
            $relations[] = 'customer';
        }

        $query = Order::query()
            ->with($relations)
            ->search($request->string('search')->toString());

        (new OrderTableSchemaProvider())->applyFilters($query, $request);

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
        $this->orderService->hydrateDeliveryContext($paginator->getCollection());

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

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới đơn hàng từ payload đã validate (HTTP 201).
     * =====================================================================
     *
     * INPUT: StoreOrderRequest $request.
     * OUTPUT: JsonResponse (`OrderResource`).
     * SIDE EFFECT: Ghi DB qua `OrderService::create()`.
     * EXCEPTION/TRANSACTION: Chạy `DB::transaction` bên trong `OrderService::create()`.
     * =====================================================================
     */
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy chi tiết đầy đủ một đơn hàng kèm sản phẩm và đính kèm.
     * =====================================================================
     *
     * INPUT: Request $request, Order $order.
     * OUTPUT: JsonResponse (`OrderResource`).
     * SIDE EFFECT: Eager-load `detailRelations()` còn thiếu.
     * EXCEPTION/TRANSACTION: Không có.
     * =====================================================================
     */
    public function show(Request $request, Order $order): JsonResponse
    {
        $order->loadMissing($this->orderService->detailRelations());
        $this->orderService->hydrateDeliveryContext([$order]);

        return BaseResponse::success(
            (new OrderResource($order))->resolve($request),
            'Lấy chi tiết đơn hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cấp Signed URL trang in A4 (`/orders/{order}/print`).
     * =====================================================================
     */
    public function printDocument(Order $order): JsonResponse
    {
        $printUrl = URL::temporarySignedRoute(
            'order.orders.print.page',
            now()->addMinutes(30),
            ['order' => $order->id],
            absolute: false,
        );

        return BaseResponse::success([
            'order_id'   => (int) $order->id,
            'order_code' => (string) $order->order_code,
            'print_url'  => $printUrl,
        ], 'Tạo trang in đơn hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Render trực tiếp trang in A4 tại URL `/orders/{order}/print` (đã xác thực chữ ký).
     * =====================================================================
     */
    public function showPrintPage(Order $order, OrderPrintDocumentService $printService): Response
    {
        return response($printService->renderOrder($order), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật thông tin và danh sách sản phẩm của đơn hàng.
     * =====================================================================
     *
     * INPUT: UpdateOrderRequest $request, Order $order.
     * OUTPUT: JsonResponse (`OrderResource`).
     * SIDE EFFECT: Ghi DB qua `OrderService::update()`.
     * EXCEPTION/TRANSACTION: Bắt buộc qua khóa `lockForUpdate()` và kiểm tra khóa kho ký gửi.
     * =====================================================================
     */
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển nhanh trạng thái đơn hàng hoặc trạng thái thanh toán.
     * =====================================================================
     *
     * INPUT: UpdateOrderStatusRequest $request, Order $order.
     * OUTPUT: JsonResponse (`OrderResource`).
     * SIDE EFFECT: Cập nhật trạng thái qua `OrderService::updateStatus()`.
     * EXCEPTION/TRANSACTION: Theo `OrderService::update()`.
     * =====================================================================
     */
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm đơn hàng (HTTP 204).
     * =====================================================================
     *
     * INPUT: Order $order.
     * OUTPUT: JsonResponse (`204 No Content`).
     * SIDE EFFECT: Soft-delete qua `OrderService::delete()`.
     * EXCEPTION/TRANSACTION: Bị chặn HTTP 422 nếu đơn ký gửi đã xuất kho.
     * =====================================================================
     */
    public function destroy(Order $order): JsonResponse
    {
        $this->orderService->delete($order);

        return BaseResponse::noContent();
    }
}
