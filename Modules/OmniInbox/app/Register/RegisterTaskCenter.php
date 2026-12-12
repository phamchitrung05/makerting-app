<?php

namespace Modules\OmniInbox\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\OmniInbox\Adapters\InboxDesignMockupTaskCenterAdapter;
use Modules\OmniInbox\Adapters\InboxEscalationTaskCenterAdapter;
use Modules\OmniInbox\Adapters\InboxLearningTaskCenterAdapter;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các TaskCenter Adapter của OmniInbox an toàn.
 * =====================================================================
 *
 * Kiểm tra sự tồn tại của `TaskRunAdapterRegistry` trước khi đăng ký
 * `InboxDesignMockupTaskCenterAdapter` và `InboxEscalationTaskCenterAdapter`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): đăng ký các adapter chưa tồn tại vào `TaskRunAdapterRegistry`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Laravel `Container $app`.
 * - OUTPUT: void; side effect: đăng ký 2 TaskCenter adapters của OmniInbox.
 * =====================================================================
 */
class RegisterTaskCenter implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký các TaskCenter Adapter của OmniInbox nếu chưa đăng ký.
     * =====================================================================
     *
     * INPUT:
     * - $app: Container ứng dụng Laravel.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Đăng ký `InboxDesignMockupTaskCenterAdapter` và `InboxEscalationTaskCenterAdapter`.
     * =====================================================================
     */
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
            new InboxLearningTaskCenterAdapter(),
        ] as $adapter) {
            if (! $registry->has($adapter->module(), $adapter->taskType())) {
                $registry->register($adapter);
            }
        }
    }
}
