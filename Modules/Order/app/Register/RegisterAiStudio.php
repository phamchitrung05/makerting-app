<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Order\Ai\Entities\OrderItemQueryEntity;
use Modules\Order\Ai\Entities\OrderManagementQueryEntity;
use Modules\Order\Ai\Entities\OrderQueryEntity;
use Modules\Order\Ai\Reports\OrderReportMetricProvider;
use Modules\Order\Ai\Tools\RenderOrderQuoteImageTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký nguồn dữ liệu `order` vào AiAgentStudio.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if ($app->bound(QueryableEntityRegistryContract::class)) {
            $registry = $app->make(QueryableEntityRegistryContract::class);
            $registry->register(new OrderQueryEntity());
            $registry->register(new OrderManagementQueryEntity());
            $registry->register(new OrderItemQueryEntity());
        }

        if ($app->bound(ReportMetricRegistryContract::class)) {
            $app->make(ReportMetricRegistryContract::class)
                ->register(new OrderReportMetricProvider());
        }

        if ($app->bound(AgentToolRegistryContract::class)) {
            $app->make(AgentToolRegistryContract::class)
                ->register(new RenderOrderQuoteImageTool());
        }
    }
}
