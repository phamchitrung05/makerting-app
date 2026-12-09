<?php

namespace Modules\Customer\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum nguồn tiếp nhận khách hàng.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt cho nguồn khách.
 * - values(): trả mảng giá trị hợp lệ dùng cho validation.
 * - options(): trả danh sách `{value, label}` cho API `/options`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị enum `direct` | `facebook` | `zalo` | `website` | `referral` | `other`.
 * - OUTPUT: nhãn và danh sách options chuẩn hóa.
 * =====================================================================
 */
enum CustomerSource: string
{
    case Direct = 'direct';
    case Facebook = 'facebook';
    case Zalo = 'zalo';
    case Website = 'website';
    case Referral = 'referral';
    case Other = 'other';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho nguồn tiếp nhận khách hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Direct   => 'Trực tiếp',
            self::Facebook => 'Facebook',
            self::Zalo     => 'Zalo OA',
            self::Website  => 'Website',
            self::Referral => 'Giới thiệu',
            self::Other    => 'Khác',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị chuỗi hợp lệ.
     * INPUT: không. OUTPUT: list<string>.
     */
    public static function values(): array
    {
        return array_map(static fn (self $item): string => $item->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Trả danh sách options `{value, label}` phục vụ UI.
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
