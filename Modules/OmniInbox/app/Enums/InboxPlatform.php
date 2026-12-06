<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Các nền tảng tương tác tin nhắn mà OmniInbox hỗ trợ.
 */
enum InboxPlatform: string
{
    case FacebookMessenger = 'facebook_messenger';
    case ZaloOa = 'zalo_oa';
    case WebWidget = 'web_widget';

    public function label(): string
    {
        return match ($this) {
            self::FacebookMessenger => 'Facebook Messenger',
            self::ZaloOa            => 'Zalo OA',
            self::WebWidget         => 'Website Chat',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::FacebookMessenger => 'tabler-brand-messenger',
            self::ZaloOa            => 'tabler-message-circle-2',
            self::WebWidget         => 'tabler-world-www',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::FacebookMessenger => 'info',
            self::ZaloOa            => 'primary',
            self::WebWidget         => 'success',
        };
    }

    public function isImplementedInPhase1(): bool
    {
        return $this === self::FacebookMessenger;
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
