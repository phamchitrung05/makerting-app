<?php

namespace Modules\CoreAi\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module CoreAi.
 * =====================================================================
 *
 * Quản lý ánh xạ event → listener của module; khai báo listener khi nghiệp vụ
 * phát Domain Event, hoặc để auto-discover bằng $shouldDiscoverEvents.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - configureEmailVerification(): đăng ký listener xác thực email
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng $listen ánh xạ event sang listener
 * - OUTPUT: listener đăng ký vào dispatcher khi boot
 * =====================================================================
 */
class EventServiceProvider extends ServiceProvider
{
    /**
     * The event handler mappings for the application.
     *
     * @var array<string, array<int, string>>
     */
    protected $listen = [];

    /**
     * Subscriber tự động ghi telemetry từ event của `laravel/ai` vào
     * `ai_runs`, `ai_run_steps`, `ai_usage_logs`.
     *
     * @var array<int, class-string>
     */
    protected $subscribe = [
        \Modules\CoreAi\Listeners\LaravelAiTelemetrySubscriber::class,
    ];

    /**
     * Indicates if events should be discovered.
     *
     * @var bool
     */
    protected static $shouldDiscoverEvents = true;

    /**
     * Configure the proper event listeners for email verification.
     */
    protected function configureEmailVerification(): void {}
}
