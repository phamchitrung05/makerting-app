<?php

namespace Modules\Payment\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Payment\Ai\Entities\PaymentQueryEntity;
use Modules\Payment\Ai\Reports\PaymentReportMetricProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `payment` vào AiAgentStudio.
 * =====================================================================
 *
 * Được `PaymentServiceProvider::boot()` gọi để nạp `PaymentQueryEntity`
 * (cho `studio.query_data`) và `PaymentReportMetricProvider` (cho
 * `studio.executive_summary`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký Entity & ReportMetricProvider vào Registry.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container Laravel.
 * - OUTPUT: void (SIDE EFFECT: ghi `'payment'` vào 2 Registry của Core/AiAgentStudio).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký `PaymentQueryEntity` và `PaymentReportMetricProvider`.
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
                ->register(new PaymentQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new PaymentReportMetricProvider());
        }
    }
}
