<?php

namespace Modules\VisualStyle\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\TaskCenter\Registries\TaskRunAdapterRegistry;
use Modules\VisualStyle\TaskCenter\VisualStyleAnalyzeAdapter;
use Modules\VisualStyle\TaskCenter\VisualStyleDnaLabAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký toàn bộ tiến trình nền của VisualStyle vào TaskCenter.
 * =====================================================================
 *
 * Đăng ký cả 2 adapter của module:
 * - `VisualStyleAnalyzeAdapter` (`visualstyle:visual_style.analyze`)
 * - `VisualStyleDnaLabAdapter` (`visualstyle:visual_style.dna_lab`)
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(Container $app): kiểm tra an toàn và đăng ký các adapter.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Container $app.
 * - OUTPUT: void (ghi 2 adapter vào TaskRunAdapterRegistry).
 * =====================================================================
 */
class RegisterTaskCenter implements ModuleRegistrarContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Đăng ký các TaskRunAdapter của VisualStyle vào TaskCenter.
     * =====================================================================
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
            new VisualStyleAnalyzeAdapter(),
            new VisualStyleDnaLabAdapter(),
        ] as $adapter) {
            if (! $registry->has($adapter->module(), $adapter->taskType())) {
                $registry->register($adapter);
            }
        }
    }
}
