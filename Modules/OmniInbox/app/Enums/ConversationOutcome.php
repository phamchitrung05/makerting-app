<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Kết quả chốt đơn của cuộc hội thoại phục vụ lọc dữ liệu học lại.
 */
enum ConversationOutcome: string
{
    case Unknown = 'unknown';
    case Won = 'won';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'Chưa xác định',
            self::Won     => 'Đã chốt đơn',
            self::Lost    => 'Không chốt',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
