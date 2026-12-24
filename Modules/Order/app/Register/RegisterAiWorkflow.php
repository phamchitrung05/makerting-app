<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các Domain Trigger của module `Order` vào
 * `WorkflowTriggerRegistryContract` (Tầng 0 Core) cho Task W10.
 * =====================================================================
 *
 * - `order.draft_unconfirmed_after_xh`: Đơn nháp treo chưa xác nhận quá X giờ.
 * - `order.completed_unpaid`: Đơn đã hoàn thành nhưng còn dư nợ chưa thanh toán đủ.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public const TRIGGER_DRAFT_UNCONFIRMED = 'order.draft_unconfirmed_after_xh';

    public const TRIGGER_COMPLETED_UNPAID = 'order.completed_unpaid';

    public function register(Container $app): void
    {
        if (! $app->bound(WorkflowTriggerRegistryContract::class)) {
            return;
        }

        /** @var WorkflowTriggerRegistryContract $registry */
        $registry = $app->make(WorkflowTriggerRegistryContract::class);

        $registry->register(self::TRIGGER_DRAFT_UNCONFIRMED, [
            'label'       => 'Đơn nháp chưa xác nhận quá X giờ',
            'description' => 'Kích hoạt khi đơn hàng ở trạng thái nháp (draft) quá ngưỡng giờ quy định mà khách/nhân viên chưa xác nhận chốt đơn.',
            'module'      => 'order',
            'config_fields' => [
                ['key' => 'hours_threshold', 'label' => 'Số giờ chờ mặc định', 'type' => 'number', 'default' => 24],
            ],
        ]);

        $registry->register(self::TRIGGER_COMPLETED_UNPAID, [
            'label'       => 'Đơn hoàn thành còn công nợ',
            'description' => 'Kích hoạt khi đơn hàng đã hoàn thành nhưng còn dư nợ (paid_amount < total_amount) để tổng hợp báo cáo công nợ cho chủ shop.',
            'module'      => 'order',
            'config_fields' => [
                ['key' => 'min_unpaid_amount', 'label' => 'Mức dư nợ tối thiểu (VNĐ)', 'type' => 'number', 'default' => 1],
            ],
        ]);
    }
}
