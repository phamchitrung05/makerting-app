<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderPrintDocumentService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller cấp Signed URL và render trang in A4 đơn hàng.
 * =====================================================================
 *
 * Tách từ `OrderController` để giữ trách nhiệm in ấn tách biệt khỏi CRUD
 * quản trị đơn hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - printDocument(Order $order): cấp Temporary Signed URL cho tab in A4.
 * - showPrintPage(Order $order, OrderPrintDocumentService $printService): render Blade HTML trang in.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Route model binding `Order`.
 * - OUTPUT: `JsonResponse` chứa `print_url` hoặc `Response` HTML UTF-8.
 * =====================================================================
 */
class OrderPrintController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Cấp Signed URL trang in A4 (`/orders/{order}/print`).
     * =====================================================================
     *
     * INPUT: Order $order.
     * OUTPUT: JsonResponse chứa `{ order_id, order_code, print_url }`.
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
     *
     * INPUT: Order $order, OrderPrintDocumentService $printService.
     * OUTPUT: Response HTML UTF-8.
     * =====================================================================
     */
    public function showPrintPage(Order $order, OrderPrintDocumentService $printService): Response
    {
        return response($printService->renderOrder($order), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }
}
