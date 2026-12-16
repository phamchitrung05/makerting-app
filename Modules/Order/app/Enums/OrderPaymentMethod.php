<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phương thức thanh toán đơn hàng (`tiền mặt` / `chuyển khoản`).
 * =====================================================================
 */
enum OrderPaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cash = 'cash';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt phương thức thanh toán.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => 'Chuyển khoản',
            self::Cash         => 'Tiền mặt',
        };
    }

    /**
     * CHỨC NĂNG: Xuất danh sách options cho Frontend.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $method): array => [
                'value' => $method->value,
                'label' => $method->label(),
            ],
            self::cases(),
        );
    }
}
