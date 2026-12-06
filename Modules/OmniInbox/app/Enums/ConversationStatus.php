<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái xử lý của cuộc hội thoại (`inbox_conversations.status`).
 * =====================================================================
 *
 * Dùng cho lọc danh sách hội thoại trên Live Chat, tự mở lại hội thoại `resolved`
 * khi có tin nhắn khách mới và tra cứu mẫu QA đã xử lý.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn trạng thái tiếng Việt.
 * - values(): trả danh sách giá trị hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case `ConversationStatus`.
 * - OUTPUT: nhãn tiếng Việt và mảng giá trị hợp lệ.
 * =====================================================================
 */
enum ConversationStatus: string
{
    case Open = 'open';
    case Pending = 'pending';
    case Resolved = 'resolved';
    case Archived = 'archived';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt cho trạng thái hội thoại.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Open     => 'Đang mở',
            self::Pending  => 'Chờ phản hồi',
            self::Resolved => 'Đã xử lý',
            self::Archived => 'Lưu trữ',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ phục vụ validation.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
