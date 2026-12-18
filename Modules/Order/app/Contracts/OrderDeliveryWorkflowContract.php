<?php

namespace Modules\Order\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract giao hàng & đọc trạng thái vận chuyển từ `Order` lên `Shipping`.
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều: `Order` (Tầng 2) không import trực tiếp Model hay
 * Service của `Shipping` (Tầng 3); mọi thao tác chốt giao đơn 1 lần và tổng hợp
 * trạng thái các phiếu giao hàng đều đi qua Contract này.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - confirmDirectOrderDelivery(Order $order, ?int $userId = null): void.
 * - activeShipmentStatusesByOrderIds(array $orderIds): array<int, list<string>>.
 * =====================================================================
 */
interface OrderDeliveryWorkflowContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần (tạo hoặc chốt phiếu `direct_order`).
     * =====================================================================
     *
     * INPUT: Order $order, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo hoặc cập nhật `shipments` trạng thái `delivered`.
     * =====================================================================
     */
    public function confirmDirectOrderDelivery(Order $order, ?int $userId = null): void;

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách trạng thái phiếu giao còn hiệu lực (khác `cancelled`) theo nhiều `order_id`.
     * =====================================================================
     *
     * INPUT: array<int, int> $orderIds.
     * OUTPUT: array<int, list<string>> (map `order_id => [status1, status2, ...]`).
     * SIDE EFFECT: Chỉ đọc bảng `shipments`.
     * =====================================================================
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, list<string>>
     */
    public function activeShipmentStatusesByOrderIds(array $orderIds): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Áp bộ lọc `delivery_status` (trạng thái giao hàng tổng hợp) lên truy vấn `Order`.
     * =====================================================================
     *
     * @param  Builder<Order>  $query
     * @return Builder<Order>
     */
    public function applyDeliveryStatusFilter(Builder $query, string $deliveryStatus): Builder;
}
