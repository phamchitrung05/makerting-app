<?php

namespace Modules\Order\Register;

use Illuminate\Contracts\Container\Container;
use Modules\Core\Contracts\ModuleRegistrarContract;
use Modules\Core\Contracts\SystemWorkflowRegistryContract;
use Modules\Core\Contracts\WorkflowTriggerRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đăng ký các Domain Trigger của module `Order` vào
 * `WorkflowTriggerRegistryContract` (Tầng 0 Core) cho Task W10.
 * =====================================================================
 *
 * - `order.draft_unconfirmed_after_xh`: Đơn nháp treo chưa xác nhận quá X giờ.
 * - `order.completed_unpaid`: Đơn đã hoàn thành nhưng còn dư nợ chưa thanh toán đủ.
 *
 * Đồng thời khai báo quy trình hệ thống `order_debt_alert_daily` (báo nợ mỗi sáng).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(): đăng ký trigger và quy trình hệ thống.
 * - debtAlertWorkflow(): định nghĩa quy trình báo nợ, lấy số ngày và bật/tắt từ cài đặt.
 * =====================================================================
 */
class RegisterAiWorkflow implements ModuleRegistrarContract
{
    public const TRIGGER_DRAFT_UNCONFIRMED = 'order.draft_unconfirmed_after_xh';

    public const TRIGGER_COMPLETED_UNPAID = 'order.completed_unpaid';

    public const WORKFLOW_DEBT_ALERT = 'order_debt_alert_daily';

    /** CHỨC NĂNG: Đăng ký trigger và quy trình hệ thống của module Order. INPUT: Container $app. */
    public function register(Container $app): void
    {
        if ($app->bound(SystemWorkflowRegistryContract::class)) {
            $app->make(SystemWorkflowRegistryContract::class)
                ->register(self::WORKFLOW_DEBT_ALERT, fn (): array => $this->debtAlertWorkflow());
        }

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

    /**
     * =====================================================================
     * CHỨC NĂNG: Định nghĩa quy trình "Báo nợ mỗi sáng": 10:00 hằng ngày, gửi vào phòng Điều hành.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: array định nghĩa theo `SystemWorkflowRegistryContract`.
     * SIDE EFFECT: Đọc cài đặt báo nợ đang lưu để giữ đúng số ngày và trạng thái bật/tắt.
     * =====================================================================
     *
     * @return array<string, mixed>
     */
    private function debtAlertWorkflow(): array
    {
        $config = app(OrderNoticeConfig::class);

        return [
            'name'         => 'Báo nợ mỗi sáng',
            'description'  => 'Nhắn chủ shop các đơn đã giao mà khách chưa trả đủ. Mỗi đơn báo một lần, khách không nhận tin này.',
            'module_scope' => 'order',
            'trigger_type' => WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON,
            'is_active'    => $config->debtAlertEnabled(),
            'graph_json'   => [
                'viewport' => ['x' => 80, 'y' => 80, 'zoom' => 1],
                'nodes'    => [
                    [
                        'id'       => 'debt_trigger',
                        'type'     => 'trigger',
                        'position' => ['x' => 120, 'y' => 200],
                        'data'     => [
                            'label'        => 'Mỗi sáng lúc 10:00',
                            'trigger_type' => WorkflowDispatchInputDto::TRIGGER_SCHEDULE_CRON,
                            'schedule'     => ['frequency' => 'daily', 'time' => '10:00', 'weekdays' => [], 'month_day' => 1],
                            'room_id'      => null,
                        ],
                    ],
                    [
                        'id'       => 'debt_send',
                        'type'     => 'tool_action',
                        'position' => ['x' => 480, 'y' => 200],
                        'data'     => [
                            'label'            => 'Gửi báo nợ cho chủ shop',
                            'tool_key'         => 'order.send_debt_alert',
                            'output_key'       => 'debt_alert',
                            'idempotency_mode' => 'none',
                            'arguments'        => ['days' => $config->debtAlertDays()],
                        ],
                    ],
                ],
                'edges'    => [
                    ['id' => 'e_debt_1', 'source' => 'debt_trigger', 'sourceHandle' => 'out', 'target' => 'debt_send', 'label' => 'Tới giờ'],
                ],
            ],
        ];
    }
}
