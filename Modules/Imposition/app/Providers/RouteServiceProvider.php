<?php

namespace Modules\Imposition\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký route `web` và `api` cho module Imposition.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - boot(): khởi chạy lớp cha RouteServiceProvider.
 * - map(): gọi đăng ký cả nhóm route API và Web.
 * - mapWebRoutes(): nạp `routes/web.php` với middleware `web`.
 * - mapApiRoutes(): nạp `routes/api.php` với middleware `api` và prefix `/api`.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'Imposition';

    /**
     * CHỨC NĂNG: Khởi chạy RouteServiceProvider của module Imposition.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: đăng ký routing.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * CHỨC NĂNG: Điều phối ánh xạ toàn bộ route API và Web của module.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: đăng ký routes vào Laravel Router.
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * CHỨC NĂNG: Nạp file `routes/web.php` dưới nhóm middleware `web`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: đăng ký web routes.
     */
    protected function mapWebRoutes(): void
    {
        Route::middleware('web')->group(module_path($this->name, '/routes/web.php'));
    }

    /**
     * CHỨC NĂNG: Nạp file `routes/api.php` dưới middleware `api` và prefix `/api`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: đăng ký REST API routes.
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')->prefix('api')->name('api.')->group(module_path($this->name, '/routes/api.php'));
    }
}
