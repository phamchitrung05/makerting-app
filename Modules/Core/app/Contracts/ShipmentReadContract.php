<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract chỉ đọc thông tin phiếu giao hàng liên module.
 * =====================================================================
 *
 * Đặt ở tầng hạ tầng (`Modules/Core`) để các module Tầng 3 ngang cấp
 * (`Payment`, `CustomerStock`...) tra cứu phiếu giao hàng qua ranh giới
 * Contract rõ ràng thay vì đọc trực tiếp `DB::table('shipments')`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - existsActive(int $shipmentId): kiểm tra phiếu giao còn tồn tại (chưa xóa mềm).
 * - codesByIds(array $shipmentIds): map `shipment_id => shipment_code`.
 * - listSummariesForPayment(?int $orderId, ?int $customerId, int $limit): danh sách gọn cho đối soát thanh toán.
 * - listDispatchesWithItems(?int $orderId, array $customerStockIds): danh sách đợt xuất (khác cancelled) kèm items.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : Các tham số ID/lọc nguyên thủy.
 * - OUTPUT: Mảng thuần / boolean không rò rỉ Eloquent Model `Shipment`.
 * =====================================================================
 */
interface ShipmentReadContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra phiếu giao hàng có tồn tại và chưa bị xóa mềm.
     * =====================================================================
     *
     * INPUT: int $shipmentId.
     * OUTPUT: bool.
     * =====================================================================
     */
    public function existsActive(int $shipmentId): bool;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu ánh xạ `shipment_id => shipment_code` theo danh sách ID.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, string>.
     * =====================================================================
     */
    public function codesByIds(array $shipmentIds): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu danh sách phiếu giao gọn phục vụ đối soát thanh toán.
     * =====================================================================
     *
     * INPUT: ?int $orderId, ?int $customerId, int $limit.
     * OUTPUT: list<array<string, mixed>>.
     * =====================================================================
     */
    public function listSummariesForPayment(?int $orderId = null, ?int $customerId = null, int $limit = 30): array;

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đợt giao hàng hiệu lực (khác `cancelled`) kèm `items` cho ngữ cảnh xuất kho ký gửi.
     * =====================================================================
     *
     * INPUT: ?int $orderId, array<int, int> $customerStockIds.
     * OUTPUT: list<array<string, mixed>>.
     * =====================================================================
     */
    public function listDispatchesWithItems(?int $orderId, array $customerStockIds = []): array;
}
