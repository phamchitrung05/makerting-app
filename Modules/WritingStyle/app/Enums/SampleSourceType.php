<?php

namespace Modules\WritingStyle\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum loại nguồn nhập của từng bài mẫu văn phong.
 * =====================================================================
 *
 * Hỗ trợ 3 nguồn nhập bài mẫu: dán trực tiếp (`paste`), trích từ đường
 * dẫn (`url`) và tải tệp văn bản (`file`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case.
 * - OUTPUT: giá trị hợp lệ và nhãn hiển thị tiếng Việt.
 * =====================================================================
 */
enum SampleSourceType: string
{
    case Paste = 'paste';
    case Url   = 'url';
    case File  = 'file';

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ.
     * INPUT: không. OUTPUT: string[].
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Nhãn hiển thị tiếng Việt.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Paste => 'Dán nội dung',
            self::Url   => 'Từ URL',
            self::File  => 'Từ tệp tải lên',
        };
    }
}
