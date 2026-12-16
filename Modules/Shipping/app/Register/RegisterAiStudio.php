<?php

namespace Modules\Shipping\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Shipping\Ai\Entities\ShipmentQueryEntity;
use Modules\Shipping\Ai\Reports\ShippingReportMetricProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `shipping` vào AiAgentStudio.
 * =====================================================================
 *
 * Được `ShippingServiceProvider::boot()` gọi để nạp `ShipmentQueryEntity`
 * (cho `studio.query_data`) và `ShippingReportMetricProvider` (cho
 * `studio.executive_summary`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký Entity & ReportMetricProvider vào Registry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container Laravel.
 * - OUTPUT: void (SIDE EFFECT: ghi `'shipping'` vào 2 Registry của Core/AiAgentStudio).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `ShipmentQueryEntity` và `ShippingReportMetricProvider`.
     * =====================================================================
     *
     * INPUT: Container $app.
     * OUTPUT: void.
     * SIDE EFFECT: Ghi entity & metric provider vào Container Registry.
     * =====================================================================
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new ShipmentQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new ShippingReportMetricProvider());
        }
    }
}
