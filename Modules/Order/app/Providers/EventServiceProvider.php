<?php

namespace Modules\Order\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\Order\Events\OrderCompleted;
use Modules\Order\Events\OrderConfirmed;
use Modules\Order\Events\OrderDelivered;
use Modules\Order\Listeners\CloseConsultingSessionOnOrderConfirmedListener;
use Modules\Order\Listeners\ScheduleOrderCustomerNoticeListener;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module Order.
 * =====================================================================
 *
 * Gắn các Domain Event vòng đời đơn hàng (`OrderConfirmed`, `OrderCompleted`,
 * `OrderDelivered`) tới listener đóng phiên tư vấn và lên lịch tin thông báo khách.
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    /** @var array<string, array<int, string|array{0: class-string, 1: string}>> */
    protected $listen = [
        OrderConfirmed::class => [
            CloseConsultingSessionOnOrderConfirmedListener::class,
        ],
        OrderCompleted::class => [
            [ScheduleOrderCustomerNoticeListener::class, 'handleCompleted'],
        ],
        OrderDelivered::class => [
            [ScheduleOrderCustomerNoticeListener::class, 'handleDelivered'],
        ],
    ];

    protected static $shouldDiscoverEvents = true;

    /** CHỨC NĂNG: Tắt cấu hình email verification mặc định không dùng ở module. */
    protected function configureEmailVerification(): void {}
}
