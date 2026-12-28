<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum kiểu truy vấn tìm kiếm Visual Style V2
 * (`visual_matches.query_mode`: chỉ chữ, chỉ ảnh, hoặc kết hợp).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt mô tả kiểu tìm kiếm.
 * - values(): trả danh sách giá trị hợp lệ cho validation.
 * =====================================================================
 */
enum VisualMatchQueryMode: string
{
    case Text = 'text';
    case Image = 'image';
    case Hybrid = 'hybrid';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt tương ứng với kiểu truy vấn.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Text   => 'Chỉ mô tả văn bản',
            self::Image  => 'Chỉ ảnh tham khảo',
            self::Hybrid => 'Kết hợp ảnh & tin nhắn',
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
