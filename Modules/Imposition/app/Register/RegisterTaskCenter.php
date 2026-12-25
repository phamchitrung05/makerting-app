<?php

namespace Modules\Imposition\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Imposition\Adapters\ImpositionExportTaskCenterAdapter;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký `ImpositionExportTaskCenterAdapter` vào
 * `TaskCenter` an toàn trong `ImpositionServiceProvider::boot()`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký adapter nếu `TaskRunAdapterRegistry` đã được bind.
 * =====================================================================
 */
class RegisterTaskCenter implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký adapter theo dõi xuất file bình bài vào `TaskRunAdapterRegistry`.
     * INPUT : Container $app. OUTPUT: void. SIDE EFFECT: ghi đăng ký vào registry TaskCenter.
     */
    public function register(Container $app): void
    {
        if (! class_exists(TaskRunAdapterRegistry::class) || ! $app->bound(TaskRunAdapterRegistry::class)) {
            return;
        }

        /** @var TaskRunAdapterRegistry $registry */
        $registry = $app->make(TaskRunAdapterRegistry::class);
        $adapter = new ImpositionExportTaskCenterAdapter();

        if (! $registry->has($adapter->module(), $adapter->taskType())) {
            $registry->register($adapter);
        }
    }
}
