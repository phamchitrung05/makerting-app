<?php

namespace Modules\Shipping\Providers;

use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\ShipmentReadContract;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Customer\Services\CustomerDeletionRegistry;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Register\RegisterAiStudio;
use Modules\Shipping\Register\RegisterCore;
use Modules\Shipping\Register\RegisterMedia;
use Modules\Shipping\Services\ShipmentItemResolver;
use Modules\Shipping\Services\ShipmentReadService;
use Modules\Shipping\Services\ShipmentSnapshotResolver;
use Modules\Shipping\Services\ShippingDirectoryService;
use Modules\Shipping\Services\ShippingGuardService;
use Modules\Shipping\Services\ShippingLookupService;
use Modules\Shipping\Services\ShippingOrderWorkflowService;
use Modules\Shipping\Services\ShippingService;
use Nwidart\Modules\Support\ModuleServiceProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service Provider khởi động chính của module Shipping.
 * =====================================================================
 *
 * Khai báo migrations, config, singleton `ShippingService` và chạy các
 * registrar (`RegisterCore`, `RegisterMedia`) đăng ký quyền và slot ảnh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký `ShippingService`.
 * - boot(): chạy `$registrars` để đăng ký quyền `shipping.*` và slot `shipping.proofs`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container của Laravel.
 * - OUTPUT: Module Shipping sẵn sàng phục vụ API Admin & tích hợp `CustomerStock`.
 * =====================================================================
 */
class ShippingServiceProvider extends ModuleServiceProvider
{
    /** Tên module PascalCase. */
    protected string $name = 'Shipping';

    /** Tên alias chữ thường (`shipping`). */
    protected string $nameLower = 'shipping';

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
        RegisterMedia::class,
        RegisterAiStudio::class,
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `ShippingService` làm singleton trong Service Container.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Bind singleton `ShippingService`.
     * =====================================================================
     */
    public function register(): void
    {
        parent::register();

        $this->app->singleton(ShipmentItemResolver::class);
        $this->app->singleton(ShipmentReadService::class);
        $this->app->singleton(ShipmentReadContract::class, ShipmentReadService::class);
        $this->app->singleton(ShippingDirectoryService::class);
        $this->app->singleton(ShipmentSnapshotResolver::class);
        $this->app->singleton(ShippingLookupService::class);
        $this->app->singleton(ShippingGuardService::class);
        $this->app->singleton(ShippingOrderWorkflowService::class);
        $this->app->singleton(ShippingService::class);

        if (interface_exists(ShippingDirectoryContract::class)) {
            $this->app->singleton(ShippingDirectoryContract::class, ShippingDirectoryService::class);
        }

        if (interface_exists(OrderDeliveryWorkflowContract::class)) {
            $this->app->singleton(OrderDeliveryWorkflowContract::class, ShippingOrderWorkflowService::class);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Boot module và kích hoạt các Registrar quyền + media slot.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Đăng ký quyền `shipping.*` vào `PermissionRegistry` và slot `shipping.proofs`.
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
                'shipping',
                static function (int $customerId, array $orderIds): int {
                    $shipments = Shipment::query()
                        ->where(static function ($query) use ($customerId, $orderIds): void {
                            $query->where('customer_id', $customerId);
                            if ($orderIds !== []) {
                                $query->orWhereIn('order_id', $orderIds);
                            }
                        })
                        ->get(['id']);

                    foreach ($shipments as $shipment) {
                        $shipment->delete();
                    }

                    return $shipments->count();
                },
            );
        }
    }
}
