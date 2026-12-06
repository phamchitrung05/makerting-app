<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Trạng thái hoạt động của kênh kết nối.
 */
enum ChannelStatus: string
{
    case Active = 'active';
    case Disconnected = 'disconnected';
    case TokenExpired = 'token_expired';
    case Paused = 'paused';

    public function label(): string
    {
        return match ($this) {
            self::Active       => 'Đang hoạt động',
            self::Disconnected => 'Ngắt kết nối',
            self::TokenExpired => 'Token hết hạn',
            self::Paused       => 'Tạm dừng',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
