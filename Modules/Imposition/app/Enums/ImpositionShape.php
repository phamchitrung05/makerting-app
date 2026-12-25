<?php

namespace Modules\Imposition\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum định nghĩa các hình dạng tem hỗ trợ bình bài.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI/báo giá.
 * - values(): trả danh sách toàn bộ giá trị chuỗi hợp lệ.
 * =====================================================================
 */
enum ImpositionShape: string
{
    case Rectangle = 'rectangle';
    case Circle = 'circle';
    case Ellipse = 'ellipse';
    case Freeform = 'freeform';

    /**
     * CHỨC NĂNG: Trả tên tiếng Việt của hình dạng tem.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::Rectangle => 'Vuông / Chữ nhật',
            self::Circle    => 'Hình tròn',
            self::Ellipse   => 'Hình Elip / Oval',
            self::Freeform  => 'Cắt bế theo hình (Die-cut)',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách toàn bộ giá trị chuỗi của Enum để dùng trong validation.
     * INPUT : không. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
