<?php

namespace Modules\WritingStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\WritingStyle\Adapters\WritingProfileAnalyzeTaskCenterAdapter;
use Modules\WritingStyle\Adapters\WritingProfileLabTaskCenterAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký toàn bộ tiến trình nền của WritingStyle vào TaskCenter.
 * =====================================================================
 *
 * Đăng ký 2 adapter của module:
 * - `WritingProfileAnalyzeTaskCenterAdapter` (`writingstyle:writing_profile.analyze`)
 * - `WritingProfileLabTaskCenterAdapter` (`writingstyle:writing_profile.dna_lab`)
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi 2 adapter vào TaskRunAdapterRegistry).
 * =====================================================================
 */
class RegisterTaskCenter implements ModuleRegistrarContract
{
    /**
     * CHỨC NĂNG: Đăng ký các TaskRunAdapter của WritingStyle vào TaskCenter.
     * INPUT: Container $app. OUTPUT: void.
     * SIDE EFFECT: cập nhật TaskRunAdapterRegistry nếu module TaskCenter đang bật.
     */
    public function register(Container $app): void
    {
        if (! class_exists(TaskRunAdapterRegistry::class) || ! $app->bound(TaskRunAdapterRegistry::class)) {
            return;
        }

        /** @var TaskRunAdapterRegistry $registry */
        $registry = $app->make(TaskRunAdapterRegistry::class);

        foreach ([
            new WritingProfileAnalyzeTaskCenterAdapter(),
            new WritingProfileLabTaskCenterAdapter(),
        ] as $adapter) {
            if (! $registry->has($adapter->module(), $adapter->taskType())) {
                $registry->register($adapter);
            }
        }
    }
}
