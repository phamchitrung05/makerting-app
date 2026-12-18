<?php

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract chỉ đọc thông tin phiếu thu/thanh toán liên module.
 * =====================================================================
 *
 * Đặt ở tầng hạ tầng (`Modules/Core`) để các module ngang cấp (như `CustomerStock`)
 * tra cứu trạng thái thu tiền theo đợt giao qua ranh giới Contract thay vì
 * truy vấn trực tiếp `DB::table('payments')`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - latestByShipmentIds(array $shipmentIds): map `shipment_id => bản ghi phiếu thu mới nhất`.
 *
 * INPUT/OUTPUT CỦA INTERFACE (tổng thể):
 * - INPUT : Danh sách `shipment_id`.
 * - OUTPUT: Mảng thuần theo `shipment_id` không rò rỉ Eloquent Model `Payment`.
 * =====================================================================
 */
interface PaymentReadContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp bản ghi phiếu thu còn hiệu lực mới nhất cho từng `shipment_id`.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, array<string, mixed>>.
     * =====================================================================
     */
    public function latestByShipmentIds(array $shipmentIds): array;
}
