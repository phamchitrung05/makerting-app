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
    /** Các trường bề mặt trong nhóm `camera` được phép học khi vai trò là `background_only`. */
    public const BACKGROUND_CAMERA_SURFACE_FIELDS = [
        'render_mode',
        'surface_texture',
        'texture_intensity',
        'detail_level',
    ];

    case Overall          = 'overall';
    case TypographyOnly   = 'typography_only';
    case LayoutOnly       = 'layout_only';
    case ColorOnly        = 'color_only';
    case IllustrationOnly = 'illustration_only';
    case BackgroundOnly   = 'background_only';
    case DecorationOnly   = 'decoration_only';
    case NegativeExample  = 'negative_example';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<array{value: string, label: string, allowed_traits: list<string>}> */
    public static function options(): array
    {
        return array_map(
            static fn (self $role): array => [
                'value'          => $role->value,
                'label'          => $role->label(),
                'allowed_traits' => $role->defaultAllowedTraits(),
            ],
            self::cases(),
        );
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::Overall          => 'Học tổng thể',
            self::TypographyOnly   => 'Chỉ học kiểu chữ',
            self::LayoutOnly       => 'Chỉ học bố cục',
            self::ColorOnly        => 'Chỉ học bảng màu',
            self::IllustrationOnly => 'Chỉ học minh họa / nét vẽ',
            self::BackgroundOnly   => 'Chỉ học chất liệu nền & khung',
            self::DecorationOnly   => 'Chỉ học họa tiết trang trí / hoa lá',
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
            self::BackgroundOnly   => ['environment', 'camera'],
            self::DecorationOnly   => ['decoration'],
            self::NegativeExample  => [],
        };
    }
}
