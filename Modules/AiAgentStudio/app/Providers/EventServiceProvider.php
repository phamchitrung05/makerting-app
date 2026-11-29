<?php

namespace Modules\AiAgentStudio\Providers;

use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký event-listener của module AiAgentStudio.
 * =====================================================================
 *
 * Quản lý ánh xạ event → listener riêng của tầng AiAgentStudio; giữ
 * cấu trúc chuẩn nwidart/laravel-modules cho các phase mở rộng tiếp theo.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - configureEmailVerification(): cấu hình xác thực email mặc định.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng $listen ánh xạ event sang listener.
 * - OUTPUT: listener đăng ký vào dispatcher khi boot.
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
