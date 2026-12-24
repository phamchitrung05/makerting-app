<?php

namespace Modules\Payment\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký Domain Triggers của module `Payment` vào
 * `WorkflowTriggerRegistryContract` (Tầng 0 Core) cho Task W10.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public const TRIGGER_DEBT_REPORT_SCHEDULED = 'payment.debt_report_scheduled';

    public const TRIGGER_OVERDUE_DEBT_ALERT = 'payment.overdue_debt_alert';

    public function register(Container $app): void
    {
        if (! $app->bound(WorkflowTriggerRegistryContract::class)) {
            return;
        }

        /** @var WorkflowTriggerRegistryContract $registry */
        $registry = $app->make(WorkflowTriggerRegistryContract::class);

        $registry->register(self::TRIGGER_DEBT_REPORT_SCHEDULED, [
            'label'       => 'Báo cáo tổng hợp công nợ định kỳ',
            'description' => 'Kích hoạt định kỳ mỗi sáng để tổng hợp toàn bộ công nợ đơn hàng chưa thu đủ và trình báo cáo cho Chủ shop.',
            'module'      => 'payment',
        ]);

        $registry->register(self::TRIGGER_OVERDUE_DEBT_ALERT, [
            'label'       => 'Cảnh báo công nợ quá hạn thanh toán',
            'description' => 'Kích hoạt khi có đơn hàng hoàn thành quá số ngày quy định nhưng vẫn chưa hoàn tất thanh toán.',
            'module'      => 'payment',
            'config_fields' => [
                ['key' => 'overdue_days', 'label' => 'Số ngày quá hạn', 'type' => 'number', 'default' => 7],
            ],
        ]);
    }
}
