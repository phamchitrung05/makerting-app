<?php

namespace Modules\CustomerStock\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\CustomerStock\Actions\IngestConsignmentOrderAction;
use Modules\Customer\Services\CustomerDeletionRegistry;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Register\RegisterAiStudio;
use Modules\CustomerStock\Register\RegisterCore;
use Modules\CustomerStock\Services\CustomerStockDispatchContextService;
use Modules\CustomerStock\Services\CustomerStockLookupService;
use Modules\CustomerStock\Services\CustomerStockOrderGroupService;
use Modules\CustomerStock\Services\CustomerStockService;
use Modules\CustomerStock\Services\OrderConsignmentGuardService;
use Modules\Order\Contracts\ConsignmentStockGuardContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động chính của module CustomerStock.
 * =====================================================================
 *
 * Khai báo migrations, config, service singleton, binding `ConsignmentStockGuardContract`
 * phục vụ bảo vệ toàn vẹn đơn ký gửi và đăng ký quyền vào tầng Core/Identity.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký `CustomerStockService` và bind `ConsignmentStockGuardContract`.
 * - boot(): chạy danh sách `$registrars` sau khi toàn bộ provider đã register.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container của Laravel.
 * - OUTPUT: Module CustomerStock sẵn sàng phục vụ Event & API Admin.
 * =====================================================================
 */
class CustomerStockServiceProvider extends ModuleServiceProvider
{
    /** Tên module PascalCase. */
    protected string $name = 'CustomerStock';

    /** Tên alias chữ thường (`customerstock`). */
    protected string $nameLower = 'customerstock';

    /**
     * @var string[]
     */
    protected array $providers = [
        EventServiceProvider::class,
        RouteServiceProvider::class,
    ];

    /**
     * @var array<int, class-string<ModuleRegistrarContract>>
     */
    protected array $registrars = [
        RegisterCore::class,
        RegisterAiStudio::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký các service và contract binding của CustomerStock vào Container.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Bind singleton `CustomerStockService` và `ConsignmentStockGuardContract`.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(IngestConsignmentOrderAction::class);
        $this->app->singleton(CustomerStockLookupService::class);
        $this->app->singleton(CustomerStockOrderGroupService::class);
        $this->app->singleton(CustomerStockDispatchContextService::class);
        $this->app->singleton(CustomerStockService::class);
        if (interface_exists(ConsignmentStockGuardContract::class)) {
            $this->app->singleton(ConsignmentStockGuardContract::class, OrderConsignmentGuardService::class);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module và kích hoạt các Registrar đăng ký quyền/tài nguyên.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký quyền `customer_stock.*` vào `PermissionRegistry`.
     * =====================================================================
     */
    public function boot(): void
    {
        parent::boot();

        foreach ($this->registrars as $registrarClass) {
            /** @var ModuleRegistrarContract $registrar */
            $registrar = new $registrarClass();
            $registrar->register($this->app);
        }

        if (class_exists(CustomerDeletionRegistry::class) && $this->app->bound(CustomerDeletionRegistry::class)) {
            $this->app->make(CustomerDeletionRegistry::class)->registerPurgeHandler(
                'customer_stock',
                static function (int $customerId, array $orderIds): int {
                    $stocks = CustomerStock::query()
                        ->where(static function ($query) use ($customerId, $orderIds): void {
                            $query->where('customer_id', $customerId);
                            if ($orderIds !== []) {
                                $query->orWhereIn('order_id', $orderIds);
                            }
                        })
                        ->get(['id']);

                    foreach ($stocks as $stock) {
                        $stock->delete();
                    }

                    return $stocks->count();
                },
            );
        }
    }
}
