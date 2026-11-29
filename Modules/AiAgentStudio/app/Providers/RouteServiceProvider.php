<?php

namespace Modules\AiAgentStudio\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký route web và api cho module AiAgentStudio.
 * =====================================================================
 *
 * Ánh xạ `routes/web.php` vào middleware `web` và `routes/api.php` vào
 * middleware `api` prefix `api/` tên `api.` theo đúng chuẩn toàn dự án.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - boot()         : khởi tạo sau đăng ký route.
 * - map()          : điều phối mapApiRoutes() và mapWebRoutes().
 * - mapWebRoutes() : gắn routes/web.php vào middleware 'web'.
 * - mapApiRoutes() : gắn routes/api.php vào middleware 'api' + prefix 'api'.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : routes/web.php và routes/api.php trong Modules/AiAgentStudio.
 * - OUTPUT: các route được nạp vào Laravel Router khi module boot.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    protected string $name = 'AiAgentStudio';

    /**
     * CHỨC NĂNG: Hook khởi động trước khi đăng ký route.
     * INPUT: không. OUTPUT: void.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * CHỨC NĂNG: Điều phối nạp route API và Web của module.
     * INPUT: không. OUTPUT: void.
     */
    public function map(): void
    {
        $this->mapApiRoutes();
        $this->mapWebRoutes();
    }

    /**
     * CHỨC NĂNG: Gắn routes/web.php vào middleware 'web'.
     * INPUT: không. OUTPUT: void.
     */
    protected function mapWebRoutes(): void
    {
        Route::middleware('web')->group(module_path($this->name, '/routes/web.php'));
    }

    /**
     * CHỨC NĂNG: Gắn routes/api.php vào middleware 'api', prefix 'api', name 'api.'.
     * INPUT: không. OUTPUT: void.
     */
    protected function mapApiRoutes(): void
    {
        Route::middleware('api')
            ->prefix('api')
            ->name('api.')
            ->group(module_path($this->name, '/routes/api.php'));
    }
}
