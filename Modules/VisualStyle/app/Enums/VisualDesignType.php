<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại thiết kế (Design Type Preset) cho
 * Visual Style V2 — quyết định thứ tự & trường DNA hiển thị trên UI/Agent.
 * =====================================================================
 */
enum VisualDesignType: string
{
    case ProductPhoto   = 'product_photo';    // Ảnh sản phẩm / Mockup (mặc định tương thích 5 DNA cũ)
    case PrintLabel     = 'print_label';      // Tem nhãn 2D
    case Logo           = 'logo';             // Logo / Nhận diện
    case CupScreenPrint = 'cup_screen_print'; // In lụa ly
    case Illustration   = 'illustration';     // Minh họa / Tạo hình
    case PackagingMenu  = 'packaging_menu';   // Bao bì / Menu

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    /** CHỨC NĂNG: Trả nhãn tiếng Việt để hiển thị. */
    public function label(): string
    {
        return match ($this) {
            self::ProductPhoto   => 'Ảnh sản phẩm / Mockup',
            self::PrintLabel     => 'Tem nhãn 2D',
            self::Logo           => 'Logo / Biểu tượng',
            self::CupScreenPrint => 'In lụa ly',
            self::Illustration   => 'Minh họa / Tạo hình',
            self::PackagingMenu  => 'Bao bì / Menu',
        };
    }

    /** Đồ họa phẳng 2D — mặc định ẩn thông số ống kính/camera khi xuất prompt. */
    public function isFlat2d(): bool
    {
        return in_array($this, [
            self::PrintLabel,
            self::Logo,
            self::CupScreenPrint,
            self::Illustration,
            self::PackagingMenu,
        ], true);
    }
}
