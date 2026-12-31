<?php

namespace Modules\Order\DTOs;

use Illuminate\Support\Carbon;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến mang thông tin một đơn hàng đến hạn báo nợ.
 * =====================================================================
 *
 * Gói gọn đối tượng `Order` kèm thời điểm giao thực tế lấy từ `Shipping`
 * và số tiền còn thiếu để truyền xuyên suốt dịch vụ báo nợ mà không gán
 * thuộc tính động lên Model.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): khởi tạo DTO bất biến với `order`, `deliveredAt`, `remainingAmount`.
 * =====================================================================
 */
final readonly class DueDebtOrderDto
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo bản ghi đơn hàng đến hạn báo nợ.
     * =====================================================================
     * INPUT : Order $order, Carbon $deliveredAt, float $remainingAmount.
     * OUTPUT: instance DueDebtOrderDto.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        public Order $order,
        public Carbon $deliveredAt,
        public float $remainingAmount,
    ) {}
}
