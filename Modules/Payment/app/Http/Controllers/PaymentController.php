<?php

namespace Modules\Payment\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Models\Order;
use Modules\Payment\Http\Requests\StorePaymentRequest;
use Modules\Payment\Http\Requests\UpdatePaymentRequest;
use Modules\Payment\Http\Requests\UpdatePaymentStatusRequest;
use Modules\Payment\Http\Resources\PaymentResource;
use Modules\Payment\Models\Payment;
use Modules\Payment\Services\PaymentService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller HTTP điều phối API Thanh toán & Công nợ (`/api/v1/admin/payment/payments`).
 * =====================================================================
 *
 * Giữ vai trò mỏng nhận request đã validate, gọi `PaymentService` và trả JSON
 * chuẩn `BaseResponse`. Hỗ trợ tra cứu nhanh đơn hàng & đợt giao hàng để ghi nhận
 * phiếu thu/chi ngay trên modal hoặc màn danh sách.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / lookupOrders() / lookupShipments().
 * - index() / show() / store() / update() / updateStatus() / destroy().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request từ Admin SPA (`paymentApi.js`).
 * - OUTPUT: JsonResponse chuẩn `BaseResponse`.
 * =====================================================================
 */
class PaymentController extends Controller
{
    private const SORTABLE_COLUMNS = [
        'id',
        'payment_code',
        'customer_name',
        'amount',
        'method',
        'status',
        'paid_at',
        'created_at',
    ];

    public function __construct(
        private readonly PaymentService $paymentService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình tùy chọn loại giao dịch, phương thức và trạng thái.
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
            $this->paymentService->options(),
            'Lấy cấu hình tùy chọn thanh toán thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh đơn hàng kèm số còn phải thu để tạo phiếu thu/chi.
     * =====================================================================
     *
     * INPUT: Request $request (`q`, `customer_id`).
     * OUTPUT: JsonResponse danh sách tối đa 20 đơn hàng mới nhất.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function lookupOrders(Request $request): JsonResponse
    {
        $keyword = trim((string) $request->query('q', ''));
        $customerId = $request->integer('customer_id') ?: null;

        $orders = Order::query()
            ->with('customer:id,name,phone')
            ->when($customerId !== null, fn ($q) => $q->where('customer_id', $customerId))
            ->when($keyword !== '', function ($q) use ($keyword) {
                $like = "%{$keyword}%";
                $q->where(function ($sub) use ($like) {
                    $sub->where('order_code', 'like', $like)
                        ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', $like)->orWhere('phone', 'like', $like));
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(function (Order $order) {
                $total = round((float) $order->total_amount, 2);
                $paid = round((float) $order->paid_amount, 2);

                return [
                    'id'               => $order->id,
                    'order_code'       => $order->order_code,
                    'customer_id'      => $order->customer_id,
                    'customer_name'    => $order->customer?->name,
                    'customer_phone'   => $order->customer?->phone,
                    'total_amount'     => $total,
                    'paid_amount'      => $paid,
                    'remaining_amount' => round(max(0.0, $total - $paid), 2),
                    'payment_status'   => $order->payment_status,
                    'status'           => $order->status,
                ];
            })
            ->values();

        return BaseResponse::success([
            'items' => $orders,
        ], 'Tìm kiếm đơn hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đợt giao hàng theo `order_id`/`customer_id` để gắn thu COD.
     * =====================================================================
     *
     * Đọc an toàn từ bảng `shipments` khi module `Shipping` đã bật để không
     * tạo phụ thuộc code chéo tầng.
     *
     * INPUT: Request $request (`order_id`, `customer_id`).
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function lookupShipments(Request $request): JsonResponse
    {
        if (! Schema::hasTable('shipments')) {
            return BaseResponse::success(['items' => []], 'Chưa bật module Shipping');
        }

        $orderId = $request->integer('order_id') ?: null;
        $customerId = $request->integer('customer_id') ?: null;

        $query = DB::table('shipments')
            ->select(['id', 'shipment_code', 'order_id', 'customer_id', 'status', 'shipping_fee', 'tracking_code', 'created_at'])
            ->whereNull('deleted_at');

        if ($orderId !== null) {
            $query->where(function ($q) use ($orderId) {
                $q->where('order_id', $orderId);
                if (Schema::hasTable('shipment_items')) {
                    $q->orWhereIn('id', function ($sub) use ($orderId) {
                        $sub->select('shipment_id')->from('shipment_items')->where('order_id', $orderId);
                    });
                }
            });
        } elseif ($customerId !== null) {
            $query->where('customer_id', $customerId);
        }

        $items = $query->orderByDesc('id')->limit(30)->get();

        return BaseResponse::success([
            'items' => $items,
        ], 'Lấy danh sách đợt giao hàng thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách giao dịch thanh toán phân trang kèm bộ lọc & KPI.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: JsonResponse (`items`, `itemsLength`, `summary_counts`).
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function index(Request $request): JsonResponse
    {
        $perPage = max(1, min($request->integer('itemsPerPage', (int) config('payment.per_page', 15)), 100));
        $sortBy = (string) $request->query('sortBy', 'id');
        if (! in_array($sortBy, self::SORTABLE_COLUMNS, true)) {
            $sortBy = 'id';
        }
        $sortDesc = strtolower((string) $request->query('sortDesc', 'desc')) === 'asc' ? 'asc' : 'desc';

        $filters = [
            'q'                => $request->query('q'),
            'status'           => $request->query('status'),
            'transaction_type' => $request->query('transaction_type'),
            'method'           => $request->query('method'),
            'order_id'         => $request->query('order_id'),
            'customer_id'      => $request->query('customer_id'),
            'shipment_id'      => $request->query('shipment_id'),
        ];

        $paginator = $this->paymentService->paginate($filters, $perPage, $sortBy, $sortDesc);
        $collection = $paginator->getCollection();
        $shipmentMap = $this->paymentService->lookupShipmentMap($collection->pluck('shipment_id')->all());

        $items = $collection
            ->map(fn (Payment $payment) => (new PaymentResource($payment, $shipmentMap))->resolve($request))
            ->values()
            ->all();

        return BaseResponse::success([
            'items'          => $items,
            'itemsLength'    => $paginator->total(),
            'summary_counts' => $this->paymentService->summaryCounts([
                'order_id'    => $filters['order_id'],
                'customer_id' => $filters['customer_id'],
                'shipment_id' => $filters['shipment_id'],
            ]),
        ], 'Lấy danh sách giao dịch thanh toán thành công', [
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
     * CHỨC NĂNG: Xem chi tiết một giao dịch thanh toán kèm ảnh bill & đợt giao.
     * =====================================================================
     *
     * INPUT: Request $request, Payment $payment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function show(Request $request, Payment $payment): JsonResponse
    {
        $detail = $this->paymentService->findDetail($payment);
        $shipmentMap = $this->paymentService->lookupShipmentMap([$detail->shipment_id]);

        return BaseResponse::success(
            (new PaymentResource($detail, $shipmentMap))->resolve($request),
            'Lấy chi tiết giao dịch thanh toán thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ghi nhận mới một giao dịch thanh toán hoặc hoàn tiền.
     * =====================================================================
     *
     * INPUT: StorePaymentRequest $request.
     * OUTPUT: JsonResponse (HTTP 201).
     * SIDE EFFECT: Ghi `payments` và đồng bộ `orders.paid_amount` + `payment_status`.
     * =====================================================================
     */
    public function store(StorePaymentRequest $request): JsonResponse
    {
        $created = $this->paymentService->create(
            $request->validated(),
            $request->user()?->id,
        );
        $shipmentMap = $this->paymentService->lookupShipmentMap([$created->shipment_id]);

        return BaseResponse::created(
            (new PaymentResource($created, $shipmentMap))->resolve($request),
            'Ghi nhận giao dịch thanh toán thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cập nhật thông tin giao dịch thanh toán & tính lại công nợ đơn.
     * =====================================================================
     *
     * INPUT: UpdatePaymentRequest $request, Payment $payment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Cập nhật `payments` và đồng bộ `Order`.
     * =====================================================================
     */
    public function update(UpdatePaymentRequest $request, Payment $payment): JsonResponse
    {
        $updated = $this->paymentService->update(
            $payment,
            $request->validated(),
            $request->user()?->id,
        );
        $shipmentMap = $this->paymentService->lookupShipmentMap([$updated->shipment_id]);

        return BaseResponse::success(
            (new PaymentResource($updated, $shipmentMap))->resolve($request),
            'Cập nhật giao dịch thanh toán thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển nhanh trạng thái đối soát giao dịch (`pending`/`confirmed`/`cancelled`).
     * =====================================================================
     *
     * INPUT: UpdatePaymentStatusRequest $request, Payment $payment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Đổi `status`, lưu `confirmed_by` và tính lại `orders.paid_amount` + `payment_status`.
     * =====================================================================
     */
    public function updateStatus(UpdatePaymentStatusRequest $request, Payment $payment): JsonResponse
    {
        $data = $request->validated();
        $updated = $this->paymentService->updateStatus(
            $payment,
            (string) $data['status'],
            $request->user()?->id,
            $data['note'] ?? null,
        );
        $shipmentMap = $this->paymentService->lookupShipmentMap([$updated->shipment_id]);

        return BaseResponse::success(
            (new PaymentResource($updated, $shipmentMap))->resolve($request),
            'Cập nhật trạng thái thanh toán thành công',
        );
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xóa mềm giao dịch thanh toán và tự động đồng bộ lại công nợ đơn.
     * =====================================================================
     *
     * INPUT: Payment $payment.
     * OUTPUT: JsonResponse.
     * SIDE EFFECT: Soft delete `payments` và cập nhật `Order`.
     * =====================================================================
     */
    public function destroy(Payment $payment): JsonResponse
    {
        $this->paymentService->delete($payment);

        return BaseResponse::success(null, 'Đã xóa giao dịch thanh toán thành công');
    }
}
