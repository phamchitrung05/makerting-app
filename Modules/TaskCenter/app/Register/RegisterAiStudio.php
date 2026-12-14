<?php

namespace Modules\TaskCenter\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\TaskCenter\Ai\Entities\TaskRunQueryEntity;
use Modules\TaskCenter\Ai\Reports\TaskCenterReportMetricProvider;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu đọc `task_run` vào AiAgentStudio.
 * =====================================================================
 *
 * Giao tiếp một chiều qua `QueryableEntityRegistryContract` (Tầng 0),
 * an toàn khi module AiAgentStudio chưa bật hoặc chạy test cô lập.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký `TaskRunQueryEntity` vào `QueryableEntityRegistryContract`.
     * INPUT: Container $app. OUTPUT: void.
     */
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new TaskRunQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new TaskCenterReportMetricProvider());
        }
    }
}
