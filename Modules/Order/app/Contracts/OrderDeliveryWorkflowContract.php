<?php

namespace Modules\Order\Contracts;

use Illuminate\Database\Eloquent\Builder;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract giao hàng & đọc trạng thái vận chuyển từ `Order` lên `Shipping`.
 * =====================================================================
 *
 * Giữ kiến trúc 1 chiều: `Order` (Tầng 2) không import trực tiếp Model hay
 * Service của `Shipping` (Tầng 3); giao tiếp qua ID nguyên thủy không rò rỉ
 * Eloquent Model qua ranh giới Contract.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - confirmDirectOrderDelivery(int $orderId, ?int $userId = null): void.
 * - activeShipmentStatusesByOrderIds(array $orderIds): array<int, list<string>>.
 * - directDeliveredAtByOrderIds(array $orderIds): array<int, string>.
 * - applyDeliveryStatusFilter(Builder $query, string $deliveryStatus): Builder.
 * =====================================================================
 */
interface OrderDeliveryWorkflowContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Xác nhận đã giao hàng cho đơn lấy 1 lần (tạo hoặc chốt phiếu `direct_order`).
     * =====================================================================
     *
     * INPUT: int $orderId, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo hoặc cập nhật `shipments` trạng thái `delivered`.
     * =====================================================================
     */
    public function confirmDirectOrderDelivery(int $orderId, ?int $userId = null): void;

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
     * CHỨC NĂNG: Lấy thời điểm giao của các đơn đang có phiếu `direct_order` ở trạng thái đã giao.
     * =====================================================================
     *
     * INPUT: array<int, int> $orderIds.
     * OUTPUT: array<int, string> (map `order_id => thời điểm giao ISO 8601`, nhiều phiếu thì lấy lần
     *         giao mới nhất). Đơn chưa giao, phiếu đã xóa hoặc đã chuyển về chưa giao thì không có key.
     * SIDE EFFECT: Chỉ đọc bảng `shipments`.
     * =====================================================================
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, string>
     */
    public function directDeliveredAtByOrderIds(array $orderIds): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Áp bộ lọc `delivery_status` (trạng thái giao hàng tổng hợp) lên truy vấn `Order`.
     * =====================================================================
     */
    public function applyDeliveryStatusFilter(Builder $query, string $deliveryStatus): Builder;
}
