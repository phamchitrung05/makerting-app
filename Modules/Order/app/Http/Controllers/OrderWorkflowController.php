<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Http\Requests\CollectOrderPaymentRequest;
use Modules\Order\Http\Resources\OrderResource;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderWorkflowService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller xử lý các thao tác nhanh trên Phiếu trạng thái đơn hàng.
 * =====================================================================
 *
 * Tách riêng 2 endpoint thu tiền toàn bộ & xác nhận giao hàng ra khỏi
 * `OrderController` để giữ mỗi Controller mỏng và dưới 350 dòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - collectPayment(): xác nhận thu toàn bộ số tiền còn lại của đơn đã hoàn thành.
 * - confirmDelivery(): xác nhận đã giao hàng cho đơn lấy 1 lần đã hoàn thành.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `Order` theo route binding, `CollectOrderPaymentRequest` và user hiện hành.
 * - OUTPUT: `JsonResponse` chuẩn `BaseResponse` trả `OrderResource`.
 * =====================================================================
 */
class OrderWorkflowController extends Controller
{
    /** CHỨC NĂNG: Tiêm `OrderWorkflowService`. */
    public function __construct(
        private readonly OrderWorkflowService $workflowService,
    ) {}

    /**
     * CHỨC NĂNG: Xác nhận thu toàn bộ phần tiền còn lại của đơn hàng đã hoàn thành.
     * INPUT: CollectOrderPaymentRequest $request, Order $order. OUTPUT: JsonResponse.
     */
    public function collectPayment(CollectOrderPaymentRequest $request, Order $order): JsonResponse
    {
        $updated = $this->workflowService->collectFullPayment(
            $order,
            $request->validated('payment_method'),
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new OrderResource($updated))->resolve($request),
            'Đã xác nhận thu toàn bộ tiền đơn hàng',
        );
    }

    /**
     * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần đã hoàn thành.
     * INPUT: Request $request, Order $order. OUTPUT: JsonResponse.
     */
    public function confirmDelivery(Request $request, Order $order): JsonResponse
    {
        $updated = $this->workflowService->confirmDelivery(
            $order,
            $request->user()?->id,
        );

        return BaseResponse::success(
            (new OrderResource($updated))->resolve($request),
            'Đã xác nhận giao đơn hàng thành công',
        );
    }
}
