<?php

namespace Modules\Inventory\Providers;

use Modules\Core\Contracts\InventoryCatalogSyncContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Inventory\Register\RegisterAiStudio;
use Modules\Inventory\Register\RegisterCore;
use Modules\Inventory\Services\InventoryCatalogSyncService;
use Modules\Inventory\Services\InventoryLookupService;
use Modules\Inventory\Services\InventoryOrderReservationService;
use Modules\Inventory\Services\InventoryService;
use Modules\Order\Contracts\InventoryOrderReservationContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động chính của module `Inventory`.
 * =====================================================================
 *
 * Đăng ký migration, singleton services và binding 2 contract giao tiếp
 * 1 chiều cho `Product` (`InventoryCatalogSyncContract`) và `Order`
 * (`InventoryOrderReservationContract`), đồng thời kích hoạt `RegisterCore`, `RegisterAiStudio`.
 * =====================================================================
 */
class InventoryServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Inventory';

    protected string $nameLower = 'inventory';

    /**
     * @var string[]
     */
    protected array $providers = [
        RouteServiceProvider::class,
    ];

    /**
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterAiStudio::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->singleton(InventoryLookupService::class);
        $this->app->singleton(InventoryService::class);
        $this->app->singleton(InventoryCatalogSyncService::class);
        $this->app->singleton(InventoryOrderReservationService::class);

        if (interface_exists(InventoryCatalogSyncContract::class)) {
            $this->app->singleton(InventoryCatalogSyncContract::class, InventoryCatalogSyncService::class);
        }

        if (interface_exists(InventoryOrderReservationContract::class)) {
            $this->app->singleton(InventoryOrderReservationContract::class, InventoryOrderReservationService::class);
        }
    }

    public function boot(): void
    {
        parent::boot();

        foreach ($this->registrars as $registrarClass) {
            /** @var ModuleRegistrarContract $registrar */
            $registrar = new $registrarClass();
            $registrar->register($this->app);
        }
    }
}
