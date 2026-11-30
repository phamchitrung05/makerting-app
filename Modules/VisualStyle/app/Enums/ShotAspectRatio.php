<?php

namespace Modules\VisualStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum tỷ lệ khung hình gợi ý của góc chụp (shot).
 * =====================================================================
 *
 * Đồng bộ với bộ tỷ lệ chuẩn từ module `Media` (`config('media.aspect_ratios')`).
 * Driver sinh ảnh map 'W:H' sang kích thước provider cụ thể.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : string 'W:H' hoặc case.
 * - OUTPUT: enum backed + danh sách giá trị hợp lệ.
 * =====================================================================
 */
enum ShotAspectRatio: string
{
    case Square    = '1:1';  // Feed vuông, avatar
    case Standard  = '4:3';  // Ngang tiêu chuẩn
    case Feed      = '3:4';  // Facebook/Instagram feed dọc
    case Landscape = '16:9'; // YouTube thumbnail, blog hero
    case Portrait  = '9:16'; // Shorts / TikTok / Reels

    /**
     * CHỨC NĂNG: Mảng giá trị chuỗi hợp lệ.
     * INPUT: không. OUTPUT: string[].
     */
    public static function values(): array
    {
        return array_map(static fn (self $r): string => $r->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Kiểm tra string có phải tỷ lệ hỗ trợ.
     * INPUT: string $ratio. OUTPUT: bool.
     */
    public static function isValid(string $ratio): bool
    {
        return in_array($ratio, self::values(), true);
    }

    /**
     * CHỨC NĂNG: Label hiển thị UI.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Square    => 'Vuông 1:1',
            self::Standard  => 'Ngang 4:3',
            self::Feed      => 'Dọc 3:4',
            self::Landscape => 'Ngang rộng 16:9',
            self::Portrait  => 'Dọc dài 9:16',
        };
    }
}
