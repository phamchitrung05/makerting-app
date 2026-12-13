<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phương thức thanh toán & nguồn tạo đơn hàng.
 * =====================================================================
 */
enum OrderPaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cod = 'cod';
    case Cash = 'cash';
    case Other = 'other';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt phương thức thanh toán.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::BankTransfer => 'Chuyển khoản ngân hàng',
            self::Cod          => 'Thu hộ khi giao (COD)',
            self::Cash         => 'Tiền mặt trực tiếp',
            self::Other        => 'Khác',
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
