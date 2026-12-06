<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum kết quả chốt đơn của cuộc hội thoại OmniInbox.
 * =====================================================================
 *
 * Dùng để đánh dấu hội thoại thành công (`won`) hoặc thất bại (`lost`),
 * phục vụ `SearchApprovedQaTool` lọc các tình huống chất lượng làm mẫu học AI.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt kết quả hội thoại.
 * - values(): trả danh sách giá trị string hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case `ConversationOutcome`.
 * - OUTPUT: nhãn hiển thị tiếng Việt và mảng giá trị hợp lệ.
 * =====================================================================
 */
enum ConversationOutcome: string
{
    case Unknown = 'unknown';
    case Won = 'won';
    case Lost = 'lost';

    /**
     * CHỨC NĂNG: Trả về nhãn hiển thị tiếng Việt cho kết quả chốt đơn.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Unknown => 'Chưa xác định',
            self::Won     => 'Đã chốt đơn',
            self::Lost    => 'Không chốt',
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
