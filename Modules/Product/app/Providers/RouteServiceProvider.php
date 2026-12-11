<?php

namespace Modules\Product\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký route web và api cho module Product.
 * =====================================================================
 *
 * Ánh xạ `routes/web.php` vào middleware `web` và `routes/api.php` vào
 * middleware `api` với prefix `api` và name prefix `api.`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - boot(): khởi tạo sau khi đăng ký route.
 * - map(): điều phối `mapApiRoutes()` và `mapWebRoutes()`.
 * - mapWebRoutes() / mapApiRoutes(): nạp file route tương ứng.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'Product';

    /**
     * CHỨC NĂNG: Khởi tạo RouteServiceProvider trước khi nạp route.
     * INPUT: không. OUTPUT: void.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * CHỨC NĂNG: Điều phối nạp route API và Web cho module Product.
     * INPUT: không. OUTPUT: void.
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * CHỨC NĂNG: Nạp `routes/web.php` của Product vào middleware `web`.
     * INPUT: không. OUTPUT: void.
     */
    protected function mapWebRoutes(): void
    {
        Route::middleware('web')->group(module_path($this->name, '/routes/web.php'));
    }

    /**
     * CHỨC NĂNG: Nạp `routes/api.php` của Product vào middleware `api` (`/api/*`).
     * INPUT: không. OUTPUT: void.
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')->prefix('api')->name('api.')->group(module_path($this->name, '/routes/api.php'));
    }
}
