<?php

namespace Modules\Customer\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum loại nhật ký chăm sóc khách hàng (`customer_notes`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn tiếng Việt cho loại ghi chú chăm sóc.
 * - values(): trả mảng giá trị hợp lệ dùng cho validation.
 * - options(): trả danh sách `{value, label}` cho API `/options`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị enum `note` | `call` | `meeting` | `follow_up`.
 * - OUTPUT: nhãn và options chuẩn hóa.
 * =====================================================================
 */
enum CustomerNoteType: string
{
    case Note = 'note';
    case Call = 'call';
    case Meeting = 'meeting';
    case FollowUp = 'follow_up';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho loại ghi chú chăm sóc.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Note     => 'Ghi chú',
            self::Call     => 'Cuộc gọi',
            self::Meeting  => 'Gặp mặt',
            self::FollowUp => 'Nhắc hẹn',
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
     * CHỨC NĂNG: Trả danh sách options `{value, label}` cho UI.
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
