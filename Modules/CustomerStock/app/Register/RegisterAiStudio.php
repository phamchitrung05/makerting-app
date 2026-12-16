<?php

namespace Modules\CustomerStock\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\CustomerStock\Ai\Entities\CustomerStockQueryEntity;
use Modules\CustomerStock\Ai\Reports\CustomerStockReportMetricProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `customer_stock` vào AiAgentStudio.
 * =====================================================================
 *
 * Được `CustomerStockServiceProvider::boot()` gọi để nạp `CustomerStockQueryEntity`
 * (cho `studio.query_data`) và `CustomerStockReportMetricProvider` (cho
 * `studio.executive_summary`) theo kiến trúc 1 chiều.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký Entity & ReportMetricProvider nếu Registry đã bind.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container Laravel.
 * - OUTPUT: void (SIDE EFFECT: ghi `'customer_stock'` vào 2 Registry của Core/AiAgentStudio).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `CustomerStockQueryEntity` và `CustomerStockReportMetricProvider`.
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
                ->register(new CustomerStockQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new CustomerStockReportMetricProvider());
        }
    }
}
