<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum 6 ngăn của Kho Chất liệu Thiết kế
 * (`visual_references.ingredient_category`).
 * =====================================================================
 *
 * Mỗi ngăn tự động ánh xạ sang vai trò học DNA mặc định (`defaultRole()`)
 * và nhóm DNA tương ứng để khi gắn vào Visual Style hoặc phối động 3 lớp
 * (`dna_sources`) hệ thống không bao giờ học nhầm nhóm ngoài phạm vi.
 */
enum VisualIngredientCategory: string
{
    case FullDesign        = 'full_design';
    case Typography        = 'typography';
    case LayoutFrame       = 'layout_frame';
    case BackgroundTexture = 'background_texture';
    case ColorPalette      = 'color_palette';
    case DecorationMotif   = 'decoration_motif';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** @return list<array{value: string, label: string, default_role: string, dna_sections: list<string>}> */
    public static function options(): array
    {
        return array_map(
            static fn (self $cat): array => [
                'value'        => $cat->value,
                'label'        => $cat->label(),
                'default_role' => $cat->defaultRole()->value,
                'dna_sections' => $cat->dnaSections(),
            ],
            self::cases(),
        );
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::FullDesign        => 'Mẫu khách đã chốt',
            self::Typography        => 'Kiểu chữ (Typography)',
            self::LayoutFrame       => 'Bố cục & Khung',
            self::BackgroundTexture => 'Chất liệu nền',
            self::ColorPalette      => 'Bảng màu',
            self::DecorationMotif   => 'Họa tiết trang trí',
        };
    }

    /** CHỨC NĂNG: Trả vai trò học DNA mặc định của ngăn chất liệu. */
    public function defaultRole(): VisualReferenceRole
    {
        return match ($this) {
            self::FullDesign        => VisualReferenceRole::Overall,
            self::Typography        => VisualReferenceRole::TypographyOnly,
            self::LayoutFrame       => VisualReferenceRole::LayoutOnly,
            self::BackgroundTexture => VisualReferenceRole::BackgroundOnly,
            self::ColorPalette      => VisualReferenceRole::ColorOnly,
            self::DecorationMotif   => VisualReferenceRole::DecorationOnly,
        };
    }

    /** @return list<string> */
    public function dnaSections(): array
    {
        return $this->defaultRole()->defaultAllowedTraits();
    }
}
