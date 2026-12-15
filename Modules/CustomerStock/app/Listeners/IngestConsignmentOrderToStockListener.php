<?php

namespace Modules\CustomerStock\Listeners;

use Modules\CustomerStock\Services\CustomerStockService;
use Modules\Order\Enums\OrderType;
use Modules\Order\Events\OrderCompleted;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Listener tự động nhập kho ký gửi khi nhận Event `OrderCompleted`.
 * =====================================================================
 *
 * Chỉ xử lý khi đơn hàng hoàn thành thuộc phân loại `consignment` (`Hàng ký gửi`),
 * bỏ qua hoàn toàn các đơn `one_time` (`Hàng lấy 1 lần`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(OrderCompleted $event): kiểm tra `orderType` và ủy quyền cho `CustomerStockService`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Domain Event `OrderCompleted` từ module `Order`.
 * - OUTPUT: Gọi `ingestFromCompletedOrderId()` nếu là đơn ký gửi.
 * =====================================================================
 */
class IngestConsignmentOrderToStockListener
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm `CustomerStockService` qua Constructor Injection.
     * =====================================================================
     *
     * INPUT: CustomerStockService $stockService.
     * OUTPUT: Instance listener.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly CustomerStockService $stockService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lắng nghe `OrderCompleted` và nhập kho nếu là đơn hàng ký gửi.
     * =====================================================================
     *
     * INPUT: OrderCompleted $event.
     * OUTPUT: void.
     * SIDE EFFECT: Gọi `CustomerStockService::ingestFromCompletedOrderId()` tạo lô tồn & sổ cái.
     * =====================================================================
     */
    public function handle(OrderCompleted $event): void
    {
        if ($event->orderType !== OrderType::Consignment->value) {
            return;
        }

        $this->stockService->ingestFromCompletedOrderId(
            $event->orderId,
            $event->triggeredByUserId,
        );
    }
}
