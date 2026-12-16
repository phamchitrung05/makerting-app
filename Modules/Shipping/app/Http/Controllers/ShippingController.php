<?php

namespace Modules\Shipping\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Http\Resources\CustomerStockResource;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Services\CustomerStockService;
use Modules\Order\Models\Order;
use Modules\Shipping\Http\Requests\StoreShipmentRequest;
use Modules\Shipping\Http\Requests\UpdateShipmentRequest;
use Modules\Shipping\Http\Requests\UpdateShipmentStatusRequest;
use Modules\Shipping\Http\Resources\ShipmentResource;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Services\ShippingService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP điều phối API Vận chuyển & Xuất kho (`/api/v1/admin/shipping/shipments`).
 * =====================================================================
 *
 * Giữ vai trò mỏng nhận request đã validate, gọi `ShippingService` và trả JSON
 * thống nhất qua `BaseResponse`. Ngoài CRUD chuẩn còn cung cấp endpoint nạp nhanh
 * bối cảnh tạo phiếu (`lookupContext`: khách hàng, lô `CustomerStock` còn tồn, đơn hàng).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / lookupContext() / index() / show() / store() / update() / updateStatus() / destroy().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request từ Admin SPA (`shippingApi.js`).
 * - OUTPUT: JsonResponse chuẩn `BaseResponse`.
 * =====================================================================
 */
class ShippingController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'shipment_code',
        'customer_name',
        'shipping_fee',
        'status',
        'expected_at',
        'dispatched_at',
        'delivered_at',
        'created_at',
    ];

    public function __construct(
        private readonly ShippingService $shippingService,
        private readonly CustomerStockService $customerStockService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả tùy chọn dropdown loại phiếu, trạng thái và hình thức vận chuyển.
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
            $this->shippingService->options(),
            'Lấy cấu hình tùy chọn vận chuyển thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh khách hàng phục vụ chọn người nhận khi tạo phiếu giao.
     * =====================================================================
     *
     * INPUT: Request $request (`q`).
     * OUTPUT: JsonResponse danh sách khách hàng tối đa 20 dòng.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupCustomers(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->query('q', ''));

        $customers = Customer::query()
            ->select(['id', 'name', 'phone', 'address'])
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = "%{$keyword}%";
                $q->where(function ($sub) use ($like) {
                    $sub->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('address', 'like', $like);
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get();

        return BaseResponse::success([
            'items' => $customers,
        ], 'Tìm kiếm khách hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh đơn hàng (ưu tiên đơn của khách đang chọn) khi tạo phiếu giao thẳng.
     * =====================================================================
     *
     * INPUT: Request $request (`q`, `customer_id`).
     * OUTPUT: JsonResponse danh sách đơn hàng kèm sản phẩm của đơn.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupOrders(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->query('q', ''));
        $customerId = $request->integer('customer_id') ?: null;

        $orders = Order::query()
            ->with(['customer:id,name,phone,address', 'items'])
            ->when($customerId !== null, fn ($q) => $q->where('customer_id', $customerId))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = "%{$keyword}%";
                $q->where('order_code', 'like', $like);
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (Order $order) => [
                'id'          => $order->id,
                'order_code'  => $order->order_code,
                'order_type'  => $order->order_type,
                'status'      => $order->status,
                'customer_id' => $order->customer_id,
                'customer'    => $order->customer,
                'items'       => $order->items->map(fn ($item) => [
                    'order_item_id' => $item->id,
                    'order_id'      => $order->id,
                    'product_name'  => $item->product_name,
                    'variant_name'  => $item->variant_name,
                    'sku'           => $item->sku,
                    'unit'          => $item->unit ?: 'cái',
                    'quantity'      => (int) $item->quantity,
                ])->values()->all(),
            ])
            ->values();

        return BaseResponse::success([
            'items' => $orders,
        ], 'Tìm kiếm đơn hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp dữ liệu ngữ cảnh để tạo phiếu xuất/giao hàng nhanh.
     * =====================================================================
     *
     * Hỗ trợ 3 tham số truy vấn: `customer_id`, `order_id`, `stock_id` -> trả thông tin
     * khách hàng (gợi ý người nhận), đơn hàng nguồn (nếu có) và danh sách lô `CustomerStock`
     * còn tồn sẵn sàng xuất kho.
     *
     * INPUT: Request $request.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupContext(Request $request): JsonResponse
    {
        $customerId = $request->integer('customer_id') ?: null;
        $orderId = $request->integer('order_id') ?: null;
        $stockId = $request->integer('stock_id') ?: null;

        $selectedStock = null;
        if ($stockId !== null) {
            $selectedStock = CustomerStock::query()
                ->with($this->customerStockService->detailRelations(false))
                ->findOrFail($stockId);
            $customerId = $customerId ?? $selectedStock->customer_id;
            $orderId = $orderId ?? $selectedStock->order_id;
        }

        $order = null;
        if ($orderId !== null) {
            $order = Order::query()
                ->with(['customer:id,name,phone,address', 'items'])
                ->find($orderId);

            if ($order !== null && $customerId === null) {
                $customerId = $order->customer_id;
            }
        }

        $customer = null;
        if ($customerId !== null) {
            $customer = Customer::query()
                ->select(['id', 'name', 'phone', 'address'])
                ->find($customerId);
        }

        $availableStocks = [];
        if ($customerId !== null || $orderId !== null) {
            $stocks = CustomerStock::query()
                ->with($this->customerStockService->detailRelations(false))
                ->forCustomer($customerId)
                ->forOrder($orderId)
                ->onlyAvailable(true)
                ->orderByDesc('id')
                ->limit(100)
                ->get();

            $availableStocks = CustomerStockResource::collection($stocks)
                ->resolve($request);
        }

        return BaseResponse::success([
            'customer'         => $customer,
            'order'            => $order ? [
                'id'         => $order->id,
                'order_code' => $order->order_code,
                'order_type' => $order->order_type,
                'status'     => $order->status,
                'items'      => $order->items->map(fn ($item) => [
                    'order_item_id' => $item->id,
                    'order_id'      => $order->id,
                    'product_name'  => $item->product_name,
                    'variant_name'  => $item->variant_name,
                    'sku'           => $item->sku,
                    'unit'          => $item->unit ?: 'cái',
                    'quantity'      => (int) $item->quantity,
                ])->values()->all(),
            ] : null,
            'selected_stock'   => $selectedStock
                ? (new CustomerStockResource($selectedStock))->resolve($request)
                : null,
            'available_stocks' => $availableStocks,
        ], 'Lấy dữ liệu ngữ cảnh tạo phiếu xuất thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách phiếu giao hàng phân trang kèm bộ lọc & KPI.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: JsonResponse (`items`, `itemsLength`, `summary_counts`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min($request->integer('itemsPerPage', 15), 100));
        $sortBy = (string) $request->query('sortBy', 'id');
        if (! in_array($sortBy, self::SORTABLE_COLUMNS, true)) {
            $sortBy = 'id';
        }
        $sortDesc = strtolower((string) $request->query('sortDesc', 'desc')) === 'asc' ? 'asc' : 'desc';

        $filters = [
            'q'                 => $request->query('q'),
            'status'            => $request->query('status'),
            'shipment_type'     => $request->query('shipment_type'),
            'shipping_method'   => $request->query('shipping_method'),
            'customer_id'       => $request->query('customer_id'),
            'order_id'          => $request->query('order_id'),
            'customer_stock_id' => $request->query('customer_stock_id'),
        ];

        $paginator = $this->shippingService->paginate($filters, $perPage, $sortBy, $sortDesc);

        return BaseResponse::success([
            'items'          => ShipmentResource::collection($paginator->getCollection())->resolve($request),
            'itemsLength'    => $paginator->total(),
            'summary_counts' => $this->shippingService->summaryCounts([
                'customer_id'       => $filters['customer_id'],
                'order_id'          => $filters['order_id'],
                'customer_stock_id' => $filters['customer_stock_id'],
            ]),
        ], 'Lấy danh sách phiếu giao hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xem chi tiết một phiếu xuất/giao hàng kèm hàng hóa & chứng từ.
     * =====================================================================
     *
     * INPUT: Request $request, Shipment $shipment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function show(Request $request, Shipment $shipment): JsonResponse
    {
        $detail = $this->shippingService->findDetail($shipment);

        return BaseResponse::success(
            (new ShipmentResource($detail))->resolve($request),
            'Lấy chi tiết phiếu giao hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo mới phiếu xuất kho ký gửi hoặc giao đơn hàng.
     * =====================================================================
     *
     * INPUT: StoreShipmentRequest $request.
     * OUTPUT: JsonResponse (HTTP 201).
     * SIDE EFFECT: Ghi `shipments`, `shipment_items` và trừ `CustomerStock` nếu xuất kho ngay.
     * =====================================================================
     */
    public function store(StoreShipmentRequest $request): JsonResponse
    {
        $created = $this->shippingService->create(
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::created(
            (new ShipmentResource($created))->resolve($request),
            'Tạo phiếu giao hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật thông tin phiếu giao hàng và chuyển trạng thái nếu có.
     * =====================================================================
     *
     * INPUT: UpdateShipmentRequest $request, Shipment $shipment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Cập nhật `shipments` và điều chỉnh kho nếu đổi trạng thái qua lại.
     * =====================================================================
     */
    public function update(UpdateShipmentRequest $request, Shipment $shipment): JsonResponse
    {
        $updated = $this->shippingService->update(
            $shipment,
            $request->validated(),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new ShipmentResource($updated))->resolve($request),
            'Cập nhật phiếu giao hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển nhanh trạng thái phiếu giao (`pending` / `dispatched` / `shipping` / `delivered` / `returned` / `cancelled`).
     * =====================================================================
     *
     * INPUT: UpdateShipmentStatusRequest $request, Shipment $shipment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Tự động trừ kho (`stock_out`) hoặc hoàn kho (`return_in`) an toàn theo `is_stock_deducted`.
     * =====================================================================
     */
    public function updateStatus(UpdateShipmentStatusRequest $request, Shipment $shipment): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->shippingService->updateStatus(
            $shipment,
            (string) $data['status'],
            $request->user()?->id,
            [
                'note'          => $data['note'] ?? null,
                'carrier_name'  => $data['carrier_name'] ?? null,
                'tracking_code' => $data['tracking_code'] ?? null,
            ],
        );

        return BaseResponse::success(
            (new ShipmentResource($updated))->resolve($request),
            'Cập nhật trạng thái phiếu giao hàng thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm phiếu giao hàng (tự động hoàn kho nếu phiếu đã từng trừ kho).
     * =====================================================================
     *
     * INPUT: Request $request, Shipment $shipment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Hoàn kho `CustomerStock` nếu cần rồi soft delete `shipments`.
     * =====================================================================
     */
    public function destroy(Request $request, Shipment $shipment): JsonResponse
    {
        $this->shippingService->delete($shipment, $request->user()?->id);

        return BaseResponse::success(null, 'Đã xóa phiếu giao hàng thành công');
    }
}
