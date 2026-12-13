<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái thanh toán của đơn hàng.
 * =====================================================================
 */
enum OrderPaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Partial = 'partial';
    case Paid = 'paid';
    case Refunded = 'refunded';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt của trạng thái thanh toán.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Unpaid   => 'Chưa thanh toán',
            self::Partial  => 'Đã đặt cọc',
            self::Paid     => 'Đã thanh toán',
            self::Refunded => 'Hoàn tiền',
        };
    }

    /**
     * CHỨC NĂNG: Mã màu Vuetify cho chip thanh toán.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Unpaid   => 'warning',
            self::Partial  => 'info',
            self::Paid     => 'success',
            self::Refunded => 'secondary',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách options trả về cho Frontend.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string, color: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
                'color' => $status->color(),
            ],
            self::cases(),
        );
    }
}
