<?php

namespace Modules\Customer\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký route web và api cho module Customer.
 * =====================================================================
 *
 * Ánh xạ `routes/web.php` vào middleware `web` và `routes/api.php` vào
 * middleware `api` với prefix `api` và name prefix `api.`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - boot(): khởi tạo sau khi đăng ký route.
 * - map(): điều phối `mapApiRoutes()` và `mapWebRoutes()`.
 * - mapWebRoutes(): gắn `routes/web.php` vào middleware `web`.
 * - mapApiRoutes(): gắn `routes/api.php` vào middleware `api` + prefix `api`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : file `routes/web.php` và `routes/api.php` của module Customer.
 * - OUTPUT: route được nạp vào Laravel Router khi module boot.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'Customer';

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo RouteServiceProvider trước khi nạp route.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: gọi parent::boot().
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Điều phối nạp route API và Web cho module Customer.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: đăng ký route vào Router.
     * =====================================================================
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp `routes/web.php` của Customer vào middleware `web`.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: gắn nhóm route web.
     * =====================================================================
     */
    protected function mapWebRoutes(): void
    {
        Route::middleware('web')->group(module_path($this->name, '/routes/web.php'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp `routes/api.php` của Customer vào middleware `api`.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: gắn nhóm route prefix `api`, name `api.`.
     * =====================================================================
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')->prefix('api')->name('api.')->group(module_path($this->name, '/routes/api.php'));
    }
}
