<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Order\Ai\Entities\OrderQueryEntity;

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
            $app->make(QueryableEntityRegistryContract::class)
                ->register(new OrderQueryEntity());
        }
    }
}
