<?php

namespace Modules\AiWorkflow\Registries;

use Modules\Core\Contracts\WorkflowTriggerRegistryContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Registry quản lý danh sách loại Trigger của `AiWorkflow`.
 * =====================================================================
 *
 * Khởi tạo sẵn 4 trigger cốt lõi (`inbox_message`, `schedule_cron`,
 * `domain_event`, `manual`) và cho phép các module Tầng 4 tự đăng ký thêm
 * trigger nghiệp vụ lúc `boot()` (vd `order.completed_unpaid`).
 * =====================================================================
 */
class WorkflowTriggerRegistry implements WorkflowTriggerRegistryContract
{
    /**
     * @var array<string, array<string, mixed>>
     */
    private array $triggers = [];

    public function __construct()
    {
        $this->registerDefaults();
    }

    public function register(string $triggerType, array $definition): void
    {
        $key = trim($triggerType);
        if ($key === '') {
            return;
        }

        $this->triggers[$key] = array_merge([
            'type'        => $key,
            'label'       => $key,
            'description' => '',
            'module'      => 'core',
        ], $definition, ['type' => $key]);
    }

    public function get(string $triggerType): ?array
    {
        return $this->triggers[$triggerType] ?? null;
    }

    public function all(): array
    {
        return $this->triggers;
    }

    private function registerDefaults(): void
    {
        $this->register('inbox_message', [
            'label'       => 'Tin nhắn Inbox mới',
            'description' => 'Kích hoạt khi có tin nhắn khách hàng gửi tới kênh OmniInbox gắn workflow.',
            'module'      => 'omni_inbox',
        ]);

        $this->register('schedule_cron', [
            'label'       => 'Lịch định kỳ (Cron)',
            'description' => 'Tự động kích hoạt theo lịch hẹn giờ do Laravel Scheduler điều phối.',
            'module'      => 'ai_workflow',
        ]);

        $this->register('domain_event', [
            'label'       => 'Sự kiện hệ thống',
            'description' => 'Kích hoạt khi module nghiệp vụ phát sự kiện (đơn mới, quá hạn thanh toán...).',
            'module'      => 'core',
        ]);

        $this->register('manual', [
            'label'       => 'Chạy thủ công / Sandbox',
            'description' => 'Khởi chạy trực tiếp bởi quản trị viên hoặc từ khung test Sandbox trên Canvas.',
            'module'      => 'ai_workflow',
        ]);
    }
}
