<?php

namespace Modules\CustomerStock\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\CustomerStock\Listeners\IngestConsignmentOrderToStockListener;
use Modules\Order\Events\OrderCompleted;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener lắng nghe đơn hàng hoàn thành cho CustomerStock.
 * =====================================================================
 *
 * Kết nối Event `OrderCompleted` từ module `Order` với Listener
 * `IngestConsignmentOrderToStockListener` để tự động nhập kho ký gửi.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - configureEmailVerification(): giữ trống chuẩn Laravel Module EventServiceProvider.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng `$listen` ánh xạ Event -> Listener.
 * - OUTPUT: Đăng ký listener khi module boot.
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    /** @var array<string, array<int, string>> */
    protected $listen = [
        OrderCompleted::class => [
            IngestConsignmentOrderToStockListener::class,
        ],
    ];

    protected static $shouldDiscoverEvents = false;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tắt cấu hình xác minh email mặc định của Laravel EventServiceProvider.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    protected function configureEmailVerification(): void {}
}
