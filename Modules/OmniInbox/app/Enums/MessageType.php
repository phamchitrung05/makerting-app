<?php

namespace Modules\OmniInbox\Enums;

/**
 * CHỨC NĂNG: Định dạng nội dung tin nhắn chuẩn hóa giữa các nền tảng.
 */
enum MessageType: string
{
    case Text = 'text';
    case Image = 'image';
    case File = 'file';
    case Template = 'template';
    case Sticker = 'sticker';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
