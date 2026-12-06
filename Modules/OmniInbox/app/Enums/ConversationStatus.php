<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Trạng thái xử lý của cuộc hội thoại.
 */
enum ConversationStatus: string
{
    case Open = 'open';
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Open     => 'Đang mở',
            self::Pending  => 'Chờ phản hồi',
            self::Resolved => 'Đã xử lý',
            self::Archived => 'Lưu trữ',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
