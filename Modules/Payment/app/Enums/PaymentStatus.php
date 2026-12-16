<?php

namespace Modules\Payment\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái đối soát của giao dịch thanh toán (`PaymentStatus`).
 * =====================================================================
 *
 * Chỉ các giao dịch ở trạng thái `confirmed` mới được cộng trừ vào thực thu
 * (`orders.paid_amount`) để hỗ trợ luồng chờ đối soát ngân hàng/COD (`pending`)
 * hoặc hủy phiếu thu (`cancelled`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / toOptions().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị enum trạng thái giao dịch (`pending`, `confirmed`, `cancelled`).
 * - OUTPUT: Metadata UI và danh sách option.
 * =====================================================================
 */
enum PaymentStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Cancelled = 'cancelled';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho trạng thái đối soát giao dịch.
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
            self::Pending   => 'Chờ xác nhận',
            self::Confirmed => 'Đã xác nhận',
            self::Cancelled => 'Đã hủy',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng trạng thái giao dịch.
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
            self::Pending   => 'warning',
            self::Confirmed => 'success',
            self::Cancelled => 'error',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler đại diện trạng thái đối soát.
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
            self::Pending   => 'tabler-clock',
            self::Confirmed => 'tabler-circle-check',
            self::Cancelled => 'tabler-circle-x',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất danh sách option trạng thái cho UI/API.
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
