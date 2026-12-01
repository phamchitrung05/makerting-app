<?php

namespace Modules\AiAgentStudio\Register;

use Illuminate\Contracts\Container\Container;
use Modules\AiAgentStudio\Adapters\StudioAgentTaskCenterAdapter;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Adapter tiến trình của AiAgentStudio vào TaskCenter.
 * =====================================================================
 *
 * Cắm `StudioAgentTaskCenterAdapter` (`aiagentstudio:ai_agent.run`) vào
 * `TaskRunAdapterRegistry` một cách an toàn khi module TaskCenter đang bật.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): kiểm tra bound và đăng ký adapter.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi adapter vào TaskRunAdapterRegistry).
 * =====================================================================
 */
class RegisterTaskCenter implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký StudioAgentTaskCenterAdapter vào TaskRunAdapterRegistry.
     * =====================================================================
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: ghi adapter 'aiagentstudio:ai_agent.run' vào registry.
     */
    public function register(Container $app): void
    {
        if (! class_exists(TaskRunAdapterRegistry::class) || ! $app->bound(TaskRunAdapterRegistry::class)) {
            return;
        }

        /** @var TaskRunAdapterRegistry $registry */
        $registry = $app->make(TaskRunAdapterRegistry::class);
        $adapter = new StudioAgentTaskCenterAdapter();

        if (! $registry->has($adapter->module(), $adapter->taskType())) {
            $registry->register($adapter);
        }
    }
}
