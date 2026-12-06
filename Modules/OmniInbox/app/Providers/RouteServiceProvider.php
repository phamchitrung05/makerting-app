<?php

namespace Modules\OmniInbox\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký route web & api cho module OmniInbox.
 * =====================================================================
 *
 * Nạp `routes/api.php` dưới prefix `/api` (middleware `api`) và `routes/web.php`
 * (middleware `web`) cho module OmniInbox.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - boot(): gọi `parent::boot()` đăng ký route mặc định.
 * - map(): điều phối nạp cả API routes và Web routes.
 * - mapWebRoutes(): gắn middleware `web` cho `routes/web.php`.
 * - mapApiRoutes(): gắn middleware `api`, prefix `api` và name `api.` cho `routes/api.php`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các file route của module OmniInbox.
 * - OUTPUT: Toàn bộ endpoint Webhook và Admin API được đăng ký vào Laravel Router.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'OmniInbox';

    /**
     * CHỨC NĂNG: Khởi động RouteServiceProvider của module OmniInbox.
     * INPUT: không. OUTPUT: void.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * CHỨC NĂNG: Khai báo ánh xạ đồng thời API routes và Web routes.
     * INPUT: không. OUTPUT: void.
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * CHỨC NĂNG: Nạp file `routes/web.php` của OmniInbox với middleware `web`.
     * INPUT: không. OUTPUT: void.
     */
    protected function mapWebRoutes(): void
    {
        Route::middleware('web')->group(module_path($this->name, '/routes/web.php'));
    }

    /**
     * CHỨC NĂNG: Nạp file `routes/api.php` với middleware `api`, prefix `api`, tên `api.`.
     * INPUT: không. OUTPUT: void.
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')->prefix('api')->name('api.')->group(module_path($this->name, '/routes/api.php'));
    }
}
