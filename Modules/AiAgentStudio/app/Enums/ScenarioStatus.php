<?php

namespace Modules\AiAgentStudio\Enums;

enum ScenarioStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Disabled = 'disabled';

    public function label(): string
    {
        return match ($this) {
            self::Draft    => 'Nháp (Chờ duyệt)',
            self::Approved => 'Đang áp dụng',
            self::Disabled => 'Tạm tắt',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::Draft    => 'warning',
            self::Approved => 'success',
            self::Disabled => 'secondary',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
