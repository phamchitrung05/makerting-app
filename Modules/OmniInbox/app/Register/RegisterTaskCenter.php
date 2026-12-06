<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\OmniInbox\Adapters\InboxDesignMockupTaskCenterAdapter;
use Modules\OmniInbox\Adapters\InboxEscalationTaskCenterAdapter;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các TaskCenter Adapter của OmniInbox an toàn.
 * =====================================================================
 */
class RegisterTaskCenter implements ModuleRegistrarContract
{
    public function register(Container $app): void
    {
        if (! class_exists(TaskRunAdapterRegistry::class) || ! $app->bound(TaskRunAdapterRegistry::class)) {
            return;
        }

        /** @var TaskRunAdapterRegistry $registry */
        $registry = $app->make(TaskRunAdapterRegistry::class);

        foreach ([
            new InboxDesignMockupTaskCenterAdapter(),
            new InboxEscalationTaskCenterAdapter(),
        ] as $adapter) {
            if (! $registry->has($adapter->module(), $adapter->taskType())) {
                $registry->register($adapter);
            }
        }
    }
}
