<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum nguồn gốc của ảnh tham chiếu (`visual_references`).
 * =====================================================================
 */
enum VisualReferenceSource: string
{
    case Upload    = 'upload';
    case Customer  = 'customer';
    case Pinterest = 'pinterest';
    case Legacy    = 'legacy';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function label(): string
    {
        return match ($this) {
            self::Upload    => 'Nhân viên tải lên',
            self::Customer  => 'Ảnh khách gửi',
            self::Pinterest => 'Nguồn Pinterest',
            self::Legacy    => 'Ảnh Style cũ (v1)',
        };
    }
}
