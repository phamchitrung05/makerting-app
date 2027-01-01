<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: BackedEnum góc tiếp cận thiết kế của từng phương án
 * trong bộ phối đa phương án (`visual_exploration_variants.angle_key`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI.
 * - values(): trả danh sách toàn bộ giá trị hợp lệ cho validation.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Góc phương án → giá trị lưu trữ và nhãn hiển thị.
 * =====================================================================
 */
enum VisualExplorationAngle: string
{
    case BestFit = 'best_fit';
    case AltTypography = 'alt_typography';
    case AltStylePalette = 'alt_style_palette';
    case AltColorPalette = 'alt_color_palette';
    case AltMotifCreative = 'alt_motif_creative';
    case CustomerHistory = 'customer_history';
    case CustomHybrid = 'custom_hybrid';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt của góc tiếp cận phương án.
     * INPUT : không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return match ($this) {
            self::BestFit          => 'Đúng sát yêu cầu nhất',
            self::AltTypography    => 'Đổi kiểu chữ & khung',
            self::AltStylePalette  => 'Đổi phong cách nền & tông màu',
            self::AltColorPalette  => 'Đổi bảng màu',
            self::AltMotifCreative => 'Đổi họa tiết nhấn',
            self::CustomerHistory  => 'Theo gu đã chốt của khách',
            self::CustomHybrid     => 'Ghép chéo tùy chọn',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị chuỗi hợp lệ dùng trong validation.
     * INPUT : không. OUTPUT: list<string>. SIDE EFFECT: không.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
