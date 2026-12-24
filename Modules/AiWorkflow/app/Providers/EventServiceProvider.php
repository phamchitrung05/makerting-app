<?php

namespace Modules\AiWorkflow\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module AiWorkflow.
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    /** @var array<string, array<int, string>> */
    protected $listen = [];

    protected static $shouldDiscoverEvents = false;

    protected function configureEmailVerification(): void {}
}
