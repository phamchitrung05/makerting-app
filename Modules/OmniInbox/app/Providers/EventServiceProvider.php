<?php

namespace Modules\OmniInbox\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Listeners\ScheduleInboundAiDebounce;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener nội bộ của module OmniInbox.
 * =====================================================================
 *
 * Kết nối `InboundMessageReceived` với listener `ScheduleInboundAiDebounce`
 * để tự động lập lịch AI debounce sau mỗi tin nhắn khách đến.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có (khai báo mảng `$listen` cho Laravel EventServiceProvider).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng `$listen` ánh xạ Event -> Listener.
 * - OUTPUT: Đăng ký listener vào Event Dispatcher khi module khởi động.
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    protected $listen = [
        InboundMessageReceived::class => [
            ScheduleInboundAiDebounce::class,
        ],
    ];

    protected static $shouldDiscoverEvents = false;
}
