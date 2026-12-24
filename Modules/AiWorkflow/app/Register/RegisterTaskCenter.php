<?php

namespace Modules\AiWorkflow\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiWorkflow\Adapters\AiWorkflowRunTaskCenterAdapter;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký `AiWorkflowRunTaskCenterAdapter` vào `TaskCenter`
 * an toàn (kiểm tra `class_exists` & `$app->bound`).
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
        $adapter = new AiWorkflowRunTaskCenterAdapter();

        if (! $registry->has($adapter->module(), $adapter->taskType())) {
            $registry->register($adapter);
        }
    }
}
