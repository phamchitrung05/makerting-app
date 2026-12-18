<?php

namespace Modules\Payment\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái đối soát của giao dịch thanh toán (`PaymentStatus`).
 * =====================================================================
 *
 * Chỉ các giao dịch ở trạng thái `confirmed` mới được cộng trừ vào thực thu
 * (`orders.paid_amount`).
 *
 * Gồm 2 trạng thái chính:
 * - `pending`   : Chưa thu (chờ xác nhận).
 * - `confirmed` : Đã thu (đã xác nhận).
 * =====================================================================
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho trạng thái đối soát giao dịch.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'Chưa thu',
            self::Confirmed => 'Đã thu',
        };
    }

    /**
     * CHỨC NĂNG: Trả màu Vuetify tương ứng trạng thái giao dịch.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending   => 'warning',
            self::Confirmed => 'success',
        };
    }

    /**
     * CHỨC NĂNG: Trả icon Tabler đại diện trạng thái đối soát.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Pending   => 'tabler-clock',
            self::Confirmed => 'tabler-circle-check',
        };
    }

    /**
     * CHỨC NĂNG: Xuất danh sách option trạng thái cho UI/API.
     *
     * @return array<int, array<string, string>>
     */
    public static function toOptions(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
                'color' => $case->color(),
                'icon'  => $case->icon(),
            ],
            self::cases(),
        );
    }
}
