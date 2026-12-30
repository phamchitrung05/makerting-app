<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum nguồn gốc của ảnh tham chiếu (`visual_references`).
 * =====================================================================
 */
enum VisualReferenceSource: string
{
    case Upload        = 'upload';
    case Customer      = 'customer';
    case ApprovedOrder = 'approved_order';
    case Pinterest     = 'pinterest';
    case WebSearch     = 'web_search';
    case Legacy        = 'legacy';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::Upload        => 'Nhân viên tải lên',
            self::Customer      => 'Ảnh khách gửi',
            self::ApprovedOrder => 'Mẫu thiết kế khách đã chốt',
            self::Pinterest     => 'Nguồn Pinterest',
            self::WebSearch     => 'Tìm kiếm Web thiết kế',
            self::Legacy        => 'Ảnh từ Visual Style',
        };
    }

    /**
     * Có cho phép đính kèm trực tiếp ảnh gốc vào model sinh ảnh theo mặc định hay không.
     * Mẫu khách cũ (`approved_order` / `customer`) và ảnh sưu tầm (`pinterest` / `web_search`)
     * mặc định `false` để chỉ học thông số DNA sạch, bảo vệ thương hiệu khách cũ & bản quyền.
     */
    public function defaultAllowImageGenRef(): bool
    {
        return match ($this) {
            self::Upload, self::Legacy => true,
            self::Customer, self::ApprovedOrder, self::Pinterest, self::WebSearch => false,
        };
    }
}
