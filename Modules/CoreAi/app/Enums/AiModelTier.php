<?php

namespace Modules\CoreAi\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Phân biệt tác vụ AI văn bản mặc định và tác vụ nhanh/nhẹ.
 * CÁC HÀM/METHOD TRONG FILE:
 * - fromMixed(): chuẩn hóa enum/chuỗi, giá trị lạ dùng tầng mặc định.
 * - label(): trả nhãn tiếng Việt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): enum/chuỗi/null → tầng AI hoặc nhãn.
 * =====================================================================
 */
enum AiModelTier: string
{
    case Default = 'default';
    case Fast = 'fast';

    /** CHỨC NĂNG: Chuẩn hóa tầng AI. INPUT: enum/chuỗi/null. OUTPUT: tầng hợp lệ, không ném lỗi. */
    public static function fromMixed(self|string|null $value): self
    {
        return $value instanceof self ? $value : (self::tryFrom(strtolower(trim($value ?? ''))) ?? self::Default);
    }

    /** CHỨC NĂNG: Đặt nhãn hiển thị. INPUT: tầng hiện tại. OUTPUT: nhãn tiếng Việt. */
    public function label(): string
    {
        return match ($this) {
            self::Default => 'Mặc định (Văn bản)',
            self::Fast => 'Nhanh / Nhẹ (Fast)',
        };
    }
}
