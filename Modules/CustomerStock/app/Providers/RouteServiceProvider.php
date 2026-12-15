<?php

namespace Modules\CustomerStock\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký route web và api cho module CustomerStock.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - boot() / map() / mapWebRoutes() / mapApiRoutes().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các file routes trong `Modules/CustomerStock/routes/`.
 * - OUTPUT: Đăng ký endpoint dưới prefix `/api/v1/admin/customer-stock/...`.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'CustomerStock';

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi động RouteServiceProvider của module.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp cả route API và route Web cho module.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký routes vào Laravel Router.
     * =====================================================================
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp file `routes/web.php` với middleware `web`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký route web.
     * =====================================================================
     */
    protected function mapWebRoutes(): void
    {
        Route::middleware('web')->group(module_path($this->name, '/routes/web.php'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp file `routes/api.php` với middleware `api` và prefix `api`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký API route.
     * =====================================================================
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')->prefix('api')->name('api.')->group(module_path($this->name, '/routes/api.php'));
    }
}
