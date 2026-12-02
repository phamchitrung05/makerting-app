<?php

namespace Modules\WritingStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại ngữ cảnh nội dung chính của Writing Profile.
 * =====================================================================
 *
 * Giúp phân loại hồ sơ văn phong theo loại hình nội dung gốc (bài viết dài,
 * bài đăng mạng xã hội, kịch bản video, email hoặc tổng hợp đa kênh).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case.
 * - OUTPUT: danh sách lựa chọn chuẩn cho options API & validation.
 * =====================================================================
 */
enum WritingContentType: string
{
    case Article     = 'article';
    case SocialPost  = 'social_post';
    case VideoScript = 'video_script';
    case Email       = 'email';
    case General     = 'general';

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ cho validation.
     * INPUT: không. OUTPUT: string[].
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Danh sách options `{value, label}` cho API `/options`.
     * INPUT: không. OUTPUT: list<array{value: string, label: string}>.
     */
    public static function options(): array
    {
        return array_map(static fn (self $case): array => [
            'value' => $case->value,
            'label' => $case->label(),
        ], self::cases());
    }

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt hiển thị trên UI.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Article     => 'Bài viết (Blog / Article)',
            self::SocialPost  => 'Status / Mạng xã hội',
            self::VideoScript => 'Kịch bản Video / Vlog',
            self::Email       => 'Email Marketing',
            self::General     => 'Đa kênh tổng hợp',
        };
    }
}
