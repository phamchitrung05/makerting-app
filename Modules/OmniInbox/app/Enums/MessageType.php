<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum định dạng nội dung tin nhắn chuẩn hóa giữa các nền tảng.
 * =====================================================================
 *
 * Dùng trong `InboundMessageDto`, `OutboundMessageDto`, `InboxMessage` và
 * các FormRequest gửi tin.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - values(): trả danh sách giá trị string hợp lệ phục vụ validation.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : case `Text | Image | File | Template | Sticker`.
 * - OUTPUT: giá trị string hoặc danh sách `values()`.
 * =====================================================================
 */
enum MessageType: string
{
    case Text = 'text';
    case Image = 'image';
    case File = 'file';
    case Template = 'template';
    case Sticker = 'sticker';

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ của `MessageType`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
