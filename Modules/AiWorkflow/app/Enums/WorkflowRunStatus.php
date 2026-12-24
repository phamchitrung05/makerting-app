<?php

namespace Modules\AiWorkflow\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái thực thi của một phiên chạy `AiWorkflowRun`.
 * =====================================================================
 */
enum WorkflowRunStatus: string
{
    case Running = 'running';
    case WaitingInput = 'waiting_input';
    case WaitingApproval = 'waiting_approval';
    case Completed = 'completed';
    case Escalated = 'escalated';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Running         => 'Đang chạy',
            self::WaitingInput    => 'Chờ khách trả lời',
            self::WaitingApproval => 'Chờ duyệt',
            self::Completed       => 'Hoàn thành',
            self::Escalated       => 'Đã chuyển nhân viên',
            self::Failed          => 'Lỗi',
            self::Cancelled       => 'Đã hủy',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Running         => 'info',
            self::WaitingInput    => 'warning',
            self::WaitingApproval => 'primary',
            self::Completed       => 'success',
            self::Escalated       => 'secondary',
            self::Failed          => 'error',
            self::Cancelled       => 'secondary',
        };
    }

    public function isActive(): bool
    {
        return in_array($this, [self::Running, self::WaitingInput, self::WaitingApproval], true);
    }

    /**
     * @return list<string>
     */
    public static function activeValues(): array
    {
        return [
            self::Running->value,
            self::WaitingInput->value,
            self::WaitingApproval->value,
        ];
    }

    /**
     * @return list<array{value: string, label: string, color: string}>
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
                'color' => $case->color(),
            ],
            self::cases(),
        );
    }
}
