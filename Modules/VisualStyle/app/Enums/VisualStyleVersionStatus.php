<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái của một bản chụp phiên bản Visual Style
 * (`visual_style_versions.status`).
 * =====================================================================
 */
enum VisualStyleVersionStatus: string
{
    case Draft     = 'draft';
    case Published = 'published';
    case Archived  = 'archived';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::Draft     => 'Bản nháp',
            self::Published => 'Đã phát hành',
            self::Archived  => 'Đã lưu trữ',
        };
    }
}
