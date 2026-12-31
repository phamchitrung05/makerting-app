<?php

namespace Modules\AiWorkflow\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Trạng thái một lượt chạy theo lịch của quy trình.
 * =====================================================================
 */
enum WorkflowScheduleSlotStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case Retrying = 'retrying';
    case Completed = 'completed';
    case Failed = 'failed';
    /** Máy chủ dừng quá lâu, bỏ lượt này. */
    case Missed = 'missed';
    /** Tới giờ nhưng quy trình đang tắt. */
    case Skipped = 'skipped';

    /** CHỨC NĂNG: Nhãn tiếng Việt cho giao diện. OUTPUT: string. */
    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'Đang chờ chạy',
            self::Running   => 'Đang chạy',
            self::Retrying  => 'Đang thử lại',
            self::Completed => 'Đã chạy',
            self::Failed    => 'Bị lỗi',
            self::Missed    => 'Bỏ lỡ',
            self::Skipped   => 'Bỏ qua do đang tắt',
        };
    }

    /** CHỨC NĂNG: Màu Vuetify của nhãn. OUTPUT: string. */
    public function color(): string
    {
        return match ($this) {
            self::Completed                                => 'success',
            self::Failed                                   => 'error',
            self::Missed                                   => 'warning',
            self::Skipped                                  => 'secondary',
            self::Pending, self::Running, self::Retrying   => 'info',
        };
    }
}
