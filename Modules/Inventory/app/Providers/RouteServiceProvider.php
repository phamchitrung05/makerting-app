<?php

namespace Modules\Inventory\Providers;

use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Route;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Nạp routes API cho module `Inventory`.
 * =====================================================================
 */
class RouteServiceProvider extends ServiceProvider
{
    public function map(): void
    {
        Route::middleware('api')
            ->prefix('api')
            ->group(module_path('Inventory', '/routes/api.php'));
    }
}
