<?php

namespace Modules\Order\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract giữ chỗ, hoàn trả và trừ kho bán giữa `Order` và `Inventory`.
 * =====================================================================
 *
 * Áp dụng Dependency Inversion để `Order` gọi an toàn tới module `Inventory`
 * trong `DB::transaction`:
 * - Tạo/sửa đơn chưa hoàn thành (`pending`, `processing`) -> giữ chỗ (`reserve`).
 * - Hoàn thành đơn (`completed`) -> chuyển giữ chỗ sang trừ tồn kho thực tế (`deduct`).
 * - Hủy hoặc xóa đơn chưa hoàn thành -> nhả giữ chỗ (`release`) về lại tồn khả dụng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - syncReservation(int $orderId, ?int $userId = null): đồng bộ giữ chỗ theo `order_items`.
 * - completeReservation(int $orderId, ?int $userId = null): tiêu thụ giữ chỗ thành xuất kho khi `completed`.
 * - releaseReservation(int $orderId, ?int $userId = null): hoàn trả toàn bộ lượng đang giữ chỗ của đơn.
 * =====================================================================
 */
interface InventoryOrderReservationContract
{
    /** Đồng bộ số lượng giữ chỗ (`reserved_qty`) theo `order_items` hiện tại của đơn hàng. */
    public function syncReservation(int $orderId, ?int $userId = null): void;

    /** Chốt trừ kho thực tế (`on_hand_qty`) khi đơn hàng chuyển sang `Hoàn thành`. */
    public function completeReservation(int $orderId, ?int $userId = null): void;

    /** Nhả toàn bộ lượng đang giữ chỗ của đơn về lại tồn khả dụng khi hủy hoặc xóa đơn. */
    public function releaseReservation(int $orderId, ?int $userId = null): void;
}
