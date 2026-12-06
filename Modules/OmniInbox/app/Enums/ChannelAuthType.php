<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Phương thức xác thực kết nối kênh chat.
 */
enum ChannelAuthType: string
{
    case Token = 'token';
    case OAuth = 'oauth';
    case WidgetKey = 'widget_key';

    public function label(): string
    {
        return match ($this) {
            self::Token     => 'Access Token trực tiếp',
            self::OAuth     => 'OAuth 2.0',
            self::WidgetKey => 'Widget Key (Public Site)',
        };
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
