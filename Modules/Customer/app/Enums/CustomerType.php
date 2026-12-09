<?php

namespace Modules\Customer\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại khách hàng (Cá nhân / Doanh nghiệp).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt hiển thị trên UI.
 * - values(): trả mảng giá trị hợp lệ dùng cho validation.
 * - options(): trả danh sách `{value, label}` cho dropdown API.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị enum `individual` | `business`.
 * - OUTPUT: nhãn, danh sách giá trị và options chuẩn hóa.
 * =====================================================================
 */
enum CustomerType: string
{
    case Individual = 'individual';
    case Business = 'business';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt tương ứng với loại khách hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Individual => 'Cá nhân',
            self::Business   => 'Doanh nghiệp',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách toàn bộ giá trị chuỗi của enum.
     * INPUT: không. OUTPUT: list<string>.
     */
    public static function values(): array
    {
        return array_map(static fn (self $item): string => $item->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Trả danh sách options `{value, label}` phục vụ dropdown UI.
     * INPUT: không. OUTPUT: list<array{value: string, label: string}>.
     */
    public static function options(): array
    {
        return array_map(static fn (self $item): array => [
            'value' => $item->value,
            'label' => $item->label(),
        ], self::cases());
    }
}
