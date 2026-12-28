<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum vai trò học của từng ảnh tham chiếu khi gắn vào
 * một Visual Style (`visual_style_references.role`).
 * =====================================================================
 */
enum VisualReferenceRole: string
{
    case Overall          = 'overall';
    case TypographyOnly   = 'typography_only';
    case LayoutOnly       = 'layout_only';
    case ColorOnly        = 'color_only';
    case IllustrationOnly = 'illustration_only';
    case NegativeExample  = 'negative_example';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Overall          => 'Học tổng thể',
            self::TypographyOnly   => 'Chỉ học kiểu chữ',
            self::LayoutOnly       => 'Chỉ học bố cục',
            self::ColorOnly        => 'Chỉ học bảng màu',
            self::IllustrationOnly => 'Chỉ học minh họa / nét vẽ',
            self::NegativeExample  => 'Phản ví dụ (không học)',
        };
    }

    /** @return list<string> */
    public function defaultAllowedTraits(): array
    {
        return match ($this) {
            self::Overall          => ['composition', 'camera', 'lighting', 'environment', 'color_mood', 'typography', 'illustration', 'decoration'],
            self::TypographyOnly   => ['typography'],
            self::LayoutOnly       => ['composition'],
            self::ColorOnly        => ['color_mood'],
            self::IllustrationOnly => ['illustration'],
            self::NegativeExample  => [],
        };
    }
}
