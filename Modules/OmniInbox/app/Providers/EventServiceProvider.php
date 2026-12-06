<?php

namespace Modules\OmniInbox\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Listeners\ScheduleInboundAiDebounce;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module OmniInbox.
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
