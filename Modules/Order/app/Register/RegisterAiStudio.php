<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Order\Ai\Tools\GetOrderDetailTool;
use Modules\Order\Ai\Tools\SearchOrdersTool;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký AI Tools tra cứu đơn hàng vào AiAgentStudio.
 * =====================================================================
 */
class RegisterAiStudio implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if (! $app->bound(AgentToolRegistryContract::class)) {
            return;
        }

        /** @var AgentToolRegistryContract $registry */
        $registry = $app->make(AgentToolRegistryContract::class);
        $registry->register(new SearchOrdersTool());
        $registry->register(new GetOrderDetailTool());
    }
}
