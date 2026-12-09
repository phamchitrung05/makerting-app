<?php

namespace Modules\Customer\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái vòng đời khách hàng CRM.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt cho trạng thái khách hàng.
 * - color(): trả màu Vuetify tương ứng cho badge/chip.
 * - values(): trả mảng giá trị hợp lệ dùng cho validation.
 * - options(): trả danh sách `{value, label, color}` cho API `/options`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị enum `lead` | `active` | `vip` | `inactive`.
 * - OUTPUT: nhãn, màu sắc và danh sách lựa chọn chuẩn hóa.
 * =====================================================================
 */
enum CustomerStatus: string
{
    case Lead = 'lead';
    case Active = 'active';
    case Vip = 'vip';
    case Inactive = 'inactive';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt tương ứng với trạng thái khách hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Lead     => 'Tiềm năng',
            self::Active   => 'Đang giao dịch',
            self::Vip      => 'Khách hàng VIP',
            self::Inactive => 'Ngừng theo dõi',
        };
    }

    /**
     * CHỨC NĂNG: Trả màu chip Vuetify chuẩn cho từng trạng thái.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Lead     => 'info',
            self::Active   => 'success',
            self::Vip      => 'warning',
            self::Inactive => 'secondary',
        };
    }

    /**
     * CHỨC NĂNG: Trả danh sách giá trị chuỗi của enum.
     * INPUT: không. OUTPUT: list<string>.
     */
    public static function values(): array
    {
        return array_map(static fn (self $item): string => $item->value, self::cases());
    }

    /**
     * CHỨC NĂNG: Trả danh sách options `{value, label, color}` cho API `/options`.
     * INPUT: không. OUTPUT: list<array{value: string, label: string, color: string}>.
     */
    public static function options(): array
    {
        return array_map(static fn (self $item): array => [
            'value' => $item->value,
            'label' => $item->label(),
            'color' => $item->color(),
        ], self::cases());
    }
}
