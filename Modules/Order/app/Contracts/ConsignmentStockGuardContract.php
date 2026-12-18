<?php

namespace Modules\Order\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract kiểm soát toàn vẹn giữa `Order` và kho ký gửi.
 * =====================================================================
 *
 * Áp dụng Dependency Inversion theo chuẩn phân tầng 1 chiều của Modular
 * Monolith: `Order` (tầng 2) chỉ phụ thuộc vào interface này, còn module
 * `CustomerStock` (tầng 3) sẽ implement và đăng ký binding lúc `register()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - hasStockForOrder(int $orderId): kiểm tra đơn đã nhập kho ký gửi hay chưa.
 * - hasDispatchedStockForOrder(int $orderId): kiểm tra đơn đã phát sinh xuất kho cho khách hay chưa.
 * - revokeStockForCancelledOrder(int $orderId, ?int $userId = null): thu hồi tồn kho khi hủy đơn chưa xuất.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$orderId` cần kiểm tra trạng thái kho ký gửi và `$userId` thao tác.
 * - OUTPUT: Cờ boolean bảo vệ toàn vẹn hoặc side effect đóng tồn kho khi hủy đơn hợp lệ.
 * =====================================================================
 */
interface ConsignmentStockGuardContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng đã được nhập vào kho ký gửi (còn hiệu lực) chưa.
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: bool (`true` nếu đã tồn tại bản ghi `customer_stocks` khác `cancelled`).
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function hasStockForOrder(int $orderId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn ký gửi đã có bất kỳ số lượng nào được xuất giao chưa.
     * =====================================================================
     *
     * INPUT: int $orderId.
     * OUTPUT: bool (`true` nếu có lô hàng thuộc đơn có `delivered_qty > 0`).
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function hasDispatchedStockForOrder(int $orderId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn ký gửi vẫn còn tồn kho chưa xuất giao (`remaining_qty > 0`).
     * =====================================================================
     */
    public function hasRemainingStockForOrder(int $orderId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Thu hồi các lô kho ký gửi của đơn khi đơn bị hủy/xóa trước lúc xuất kho.
     * =====================================================================
     *
     * INPUT: int $orderId, ?int $userId.
     * OUTPUT: void.
     * SIDE EFFECT: Chuyển các lô chưa xuất thuộc đơn sang trạng thái `cancelled` và ghi sổ cái.
     * EXCEPTION/TRANSACTION: Ném ngoại lệ nghiệp vụ nếu phát hiện đã có đợt xuất kho (`delivered_qty > 0`).
     * =====================================================================
     */
    public function revokeStockForCancelledOrder(int $orderId, ?int $userId = null): void;
}
