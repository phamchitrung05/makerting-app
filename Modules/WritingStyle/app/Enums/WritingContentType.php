<?php

namespace Modules\WritingStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại 5 loại nội dung cốt lõi của Writing Profile.
 * =====================================================================
 *
 * Mỗi loại nội dung tương ứng với một bộ DNA chuyên biệt khai báo tại
 * `Modules/WritingStyle/config/dna/{content_type}.php`:
 * - `article`            : Bài viết (Blog / SEO / Chuyên sâu)
 * - `social_post`        : Status mạng xã hội
 * - `video_script`       : Kịch bản video
 * - `sales_consultation` : Văn phong tư vấn bán hàng
 * - `agent`              : Văn phong AI Agent / Trợ lý (Zalo, Messenger, Box chat)
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case.
 * - OUTPUT: danh sách lựa chọn chuẩn cho options API & validation.
 * =====================================================================
 */
enum WritingContentType: string
{
    case Article           = 'article';
    case SocialPost        = 'social_post';
    case VideoScript       = 'video_script';
    case SalesConsultation = 'sales_consultation';
    case Agent             = 'agent';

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
            self::Article           => 'Bài viết',
            self::SocialPost        => 'Status mạng xã hội',
            self::VideoScript       => 'Kịch bản video',
            self::SalesConsultation => 'Văn phong tư vấn bán hàng',
            self::Agent             => 'Văn phong AI Agent / Trợ lý',
        };
    }
}
