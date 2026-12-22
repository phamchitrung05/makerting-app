<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\URL;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Http\Requests\PrintOrdersBatchRequest;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderPrintDocumentService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller cấp Signed URL và render trang in A4 đơn hàng (đơn lẻ & hàng loạt).
 * =====================================================================
 *
 * Tách từ `OrderController` để giữ trách nhiệm in ấn tách biệt khỏi CRUD
 * quản trị đơn hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - printDocument(Order $order): cấp Temporary Signed URL cho tab in A4 một đơn.
 * - printBatch(PrintOrdersBatchRequest $request): cấp Temporary Signed URL cho in nhiều đơn.
 * - showPrintPage(Order $order, OrderPrintDocumentService $printService): render Blade HTML 1 đơn.
 * - showBatchPrintPage(Request $request, OrderPrintDocumentService $printService): render Blade HTML nhiều đơn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Route model binding `Order` hoặc danh sách ID hợp lệ.
 * - OUTPUT: `JsonResponse` chứa `print_url` hoặc `Response` HTML UTF-8.
 * =====================================================================
 */
class OrderPrintController extends Controller
{
    /**
     * CHỨC NĂNG: Cấp Signed URL trang in A4 (`/orders/{order}/print`).
     * INPUT: Order $order.
     * OUTPUT: JsonResponse chứa `{ order_id, order_code, print_url }`.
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
     * CHỨC NĂNG: Cấp 1 Signed URL trang in A4 gộp cho tối đa 50 đơn hàng đã chọn (bỏ qua đơn đã hủy).
     * INPUT: PrintOrdersBatchRequest $request.
     * OUTPUT: JsonResponse chứa `{ print_url, printed_count, skipped_cancelled_count, skipped_missing_count }`.
     */
    public function printBatch(PrintOrdersBatchRequest $request): JsonResponse
    {
        /** @var list<int> $requestedIds */
        $requestedIds = array_values(array_map('intval', $request->validated('ids')));

        $ordersById = Order::query()
            ->whereIn('id', $requestedIds)
            ->get(['id', 'status'])
            ->keyBy('id');

        $printableIds = [];
        $skippedCancelled = 0;
        $skippedMissing = 0;

        foreach ($requestedIds as $id) {
            $order = $ordersById->get($id);
            if ($order === null) {
                $skippedMissing++;
                continue;
            }

            if ($order->status === OrderStatus::Cancelled->value) {
                $skippedCancelled++;
                continue;
            }

            $printableIds[] = $id;
        }

        if ($printableIds === []) {
            $reason = $skippedCancelled > 0
                ? 'Không có đơn hàng hợp lệ để in (tất cả đơn đã chọn đều đã hủy).'
                : 'Không tìm thấy đơn hàng nào để in.';

            return BaseResponse::error($reason, 422);
        }

        $printUrl = URL::temporarySignedRoute(
            'order.orders.print.batch.page',
            now()->addMinutes(30),
            ['ids' => implode(',', $printableIds)],
            absolute: false,
        );

        return BaseResponse::success([
            'print_url'               => $printUrl,
            'printed_count'           => count($printableIds),
            'skipped_cancelled_count' => $skippedCancelled,
            'skipped_missing_count'   => $skippedMissing,
        ], 'Tạo trang in hàng loạt thành công');
    }

    /**
     * CHỨC NĂNG: Render trực tiếp trang in A4 tại URL `/orders/{order}/print` (đã xác thực chữ ký).
     * INPUT: Order $order, OrderPrintDocumentService $printService.
     * OUTPUT: Response HTML UTF-8.
     */
    public function showPrintPage(Order $order, OrderPrintDocumentService $printService): Response
    {
        return response($printService->renderOrder($order), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    /**
     * CHỨC NĂNG: Render nhiều đơn hàng vào 1 trang in A4 tại `/orders/print-batch?ids=...` (đã xác thực chữ ký).
     * INPUT: Request $request, OrderPrintDocumentService $printService.
     * OUTPUT: Response HTML UTF-8 (404 nếu không có đơn hợp lệ).
     */
    public function showBatchPrintPage(Request $request, OrderPrintDocumentService $printService): Response
    {
        $rawIds = explode(',', (string) $request->query('ids', ''));
        $ids = [];
        $seen = [];

        foreach ($rawIds as $segment) {
            $trimmed = trim($segment);
            if ($trimmed === '' || ! ctype_digit($trimmed)) {
                continue;
            }

            $id = (int) $trimmed;
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $ids[] = $id;
            if (count($ids) >= 50) {
                break;
            }
        }

        if ($ids === []) {
            abort(404, 'Không có đơn hàng hợp lệ để in.');
        }

        $orderIndex = array_flip($ids);

        $orders = Order::query()
            ->with(['customer', 'items'])
            ->whereIn('id', $ids)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->get()
            ->sortBy(static fn (Order $order): int => $orderIndex[$order->id] ?? PHP_INT_MAX)
            ->values();

        if ($orders->isEmpty()) {
            abort(404, 'Không tìm thấy đơn hàng hợp lệ để in.');
        }

        return response($printService->renderOrders($orders), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }
}
