<?php

namespace Modules\Payment\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phương thức thanh toán / hoàn tiền (`PaymentMethod`).
 * =====================================================================
 *
 * Đồng bộ hoàn toàn với tập giá trị phương thức trên `OrderPaymentMethod`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / toOptions().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị enum phương thức (`bank_transfer`, `cod`, `cash`, `other`).
 * - OUTPUT: Metadata hiển thị nhãn/màu/icon và option cho UI.
 * =====================================================================
 */
enum PaymentMethod: string
{
    case BankTransfer = 'bank_transfer';
    case Cod = 'cod';
    case Cash = 'cash';
    case Other = 'other';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho phương thức thanh toán.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng phương thức thanh toán.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function color(): string
    {
        return match ($this) {
            self::BankTransfer => 'primary',
            self::Cod          => 'info',
            self::Cash         => 'success',
            self::Other        => 'secondary',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler cho phương thức thanh toán.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function icon(): string
    {
        return match ($this) {
            self::BankTransfer => 'tabler-building-bank',
            self::Cod          => 'tabler-truck-delivery',
            self::Cash         => 'tabler-cash',
            self::Other        => 'tabler-wallet',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất danh sách option phương thức cho UI/API.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<int, array<string, string>>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public static function toOptions(): array
    {
        return array_map(
            fn (self $case) => [
                'value' => $case->value,
                'label' => $case->label(),
                'color' => $case->color(),
                'icon'  => $case->icon(),
            ],
            self::cases(),
        );
    }
}
