<?php

namespace Modules\AiAgentStudio\Enums;

enum EpisodeStatus: string
{
    case Unassigned = 'unassigned';
    case Clustered = 'clustered';
    case Assigned = 'assigned';
    case Ignored = 'ignored';

    public function label(): string
    {
        return match ($this) {
            self::Unassigned => 'Chưa phân cụm',
            self::Clustered  => 'Đã gom cụm (Chờ duyệt)',
            self::Assigned   => 'Đã gắn Tình huống',
            self::Ignored    => 'Bỏ qua / Nhiễu',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
