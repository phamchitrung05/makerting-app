<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum quyết định đầu ra của bộ tìm kiếm Style
 * (`visual_matches.decision`: khớp Top 3, từ chối an toàn, hoặc cần hỏi lại).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên Playground & Audit.
 * - values(): trả danh sách giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualMatchDecision: string
{
    case Matched = 'matched';
    case NoMatch = 'no_match';
    case NeedsClarification = 'needs_clarification';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt của quyết định đề xuất Style.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Matched            => 'Đã tìm thấy Style phù hợp',
            self::NoMatch            => 'Không có Style đạt ngưỡng',
            self::NeedsClarification => 'Cần làm rõ mâu thuẫn yêu cầu',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị hợp lệ dùng cho validation.
     * INPUT : không. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
