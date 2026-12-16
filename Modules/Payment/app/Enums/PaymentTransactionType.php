<?php

namespace Modules\Payment\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại giao dịch thu/chi (`payment` | `refund`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / toOptions().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị enum loại giao dịch thanh toán.
 * - OUTPUT: Metadata hiển thị nhãn/màu/icon và option cho UI.
 * =====================================================================
 */
enum PaymentTransactionType: string
{
    case Payment = 'payment';
    case Refund = 'refund';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho loại giao dịch.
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
            self::Payment => 'Thu tiền',
            self::Refund  => 'Hoàn tiền',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng loại giao dịch.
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
            self::Payment => 'success',
            self::Refund  => 'warning',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler đại diện cho loại giao dịch.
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
            self::Payment => 'tabler-arrow-down-left',
            self::Refund  => 'tabler-arrow-up-right',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất danh sách option cho UI/API.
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
