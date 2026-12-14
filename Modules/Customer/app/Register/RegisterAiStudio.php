<?php

namespace Modules\Customer\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Customer\Ai\Entities\CustomerQueryEntity;
use Modules\Customer\Ai\Reports\CustomerReportMetricProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `customer` vào AiAgentStudio.
 * =====================================================================
 *
 * Được `CustomerServiceProvider::boot()` gọi để nạp `CustomerQueryEntity`
 * vào `QueryableEntityRegistryContract` phục vụ Universal Data Query Tool.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký `CustomerQueryEntity` nếu Registry đã bind.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Service Container Laravel.
 * - OUTPUT: void (SIDE EFFECT: ghi `customer` vào `QueryableEntityRegistryContract`).
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký `CustomerQueryEntity` vào `QueryableEntityRegistryContract`.
     * INPUT: Container $app. OUTPUT: void.
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new CustomerQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new CustomerReportMetricProvider());
        }
    }
}
