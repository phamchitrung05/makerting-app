<?php

namespace Modules\Order\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Core\Http\Responses\BaseResponse;
use Modules\Order\Services\OrderService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Controller cung cấp metadata & endpoint tra cứu cho form Order.
 * =====================================================================
 *
 * Tách từ `OrderController` theo chuẩn Controller `< 350` dòng nhằm tách biệt
 * nhóm endpoint đọc/lookup khỏi nhóm CRUD chính của đơn hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(OrderService $orderService): tiêm `OrderService`.
 * - options(): trả tùy chọn trạng thái, thanh toán, loại đơn cho UI.
 * - lookupShipping(Request $request): tra cứu phương thức vận chuyển & tài xế.
 * - lookupCustomers(Request $request): tra cứu nhanh khách hàng CRM.
 * - lookupProducts(Request $request): tra cứu nhanh sản phẩm & biến thể SKU.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP Request query params (`search`, `limit`, `ids`, `shipping_method_id`).
 * - OUTPUT: `JsonResponse` chuẩn `BaseResponse`.
 * =====================================================================
 */
class OrderLookupController extends Controller
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm `OrderService` phục vụ tra cứu và options đơn hàng.
     * =====================================================================
     *
     * INPUT: OrderService $orderService.
     * OUTPUT: Instance `OrderLookupController`.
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
     *
     * INPUT: Request $request (`shipping_method_id`).
     * OUTPUT: JsonResponse.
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
     * =====================================================================
     */
    public function lookupCustomers(Request $request): JsonResponse
    {
        $items = $this->orderService->lookupCustomers(
            $request->string('search')->toString(),
            (int) $request->integer('limit', 15),
            $this->parseIds($request->query('ids')),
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
     * =====================================================================
     */
    public function lookupProducts(Request $request): JsonResponse
    {
        $items = $this->orderService->lookupProducts(
            $request->string('search')->toString(),
            (int) $request->integer('limit', 15),
            $this->parseIds($request->query('ids')),
        );

        return BaseResponse::success(['items' => $items], 'Tra cứu sản phẩm thành công');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa tham số `ids` dạng mảng hoặc chuỗi ngăn cách dấu phẩy.
     * =====================================================================
     *
     * INPUT: mixed $rawIds.
     * OUTPUT: array<int, int>.
     * =====================================================================
     */
    private function parseIds(mixed $rawIds): array
    {
        return is_array($rawIds)
            ? array_values(array_filter(array_map('intval', $rawIds)))
            : array_values(array_filter(array_map('intval', explode(',', (string) ($rawIds ?? '')))));
    }
}
