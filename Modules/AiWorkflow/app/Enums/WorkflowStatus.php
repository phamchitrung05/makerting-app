<?php

namespace Modules\AiWorkflow\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái vòng đời của một định nghĩa quy trình `AiWorkflow`.
 * =====================================================================
 */
enum WorkflowStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft     => 'Bản nháp',
            self::Published => 'Đang hoạt động',
            self::Archived  => 'Đã lưu trữ',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft     => 'secondary',
            self::Published => 'success',
            self::Archived  => 'warning',
        };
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
