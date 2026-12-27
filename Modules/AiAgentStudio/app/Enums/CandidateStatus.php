<?php

namespace Modules\AiAgentStudio\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Trạng thái duyệt của ứng viên Q&A trong Phòng chờ
 * (`CandidateStatus`).
 * =====================================================================
 */
enum CandidateStatus: string
{
    case Pending = 'pending';
    case Approved = 'approved';
    case Merged = 'merged';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Pending  => 'Chờ duyệt',
            self::Approved => 'Đã duyệt vào kho',
            self::Merged   => 'Đã gộp / Bổ sung',
            self::Rejected => 'Đã từ chối',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
