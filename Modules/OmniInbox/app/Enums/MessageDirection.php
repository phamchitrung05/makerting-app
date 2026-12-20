<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum chiều đi/đến của tin nhắn (`inbox_messages.direction`).
 * =====================================================================
 *
 * Phân biệt tin khách gửi đến hệ thống (`inbound`) và tin nhân viên hoặc
 * AI gửi ra cho khách (`outbound`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - Không có (Backed Enum thuần).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : case `Inbound | Outbound`.
 * - OUTPUT: giá trị string `'inbound'` / `'outbound'`.
 * =====================================================================
 */
enum MessageDirection: string
{
    case Inbound = 'inbound';
    case Outbound = 'outbound';

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ của `MessageDirection`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
