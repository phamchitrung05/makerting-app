<?php

namespace Modules\Shipping\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum hình thức giao hàng cho từng đợt xuất (`ShippingMethod`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / toOptions().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị hình thức vận chuyển (`express`, `local_courier`, `freight`, `pickup`).
 * - OUTPUT: Metadata hiển thị nhãn/màu/icon và option cho UI.
 * =====================================================================
 */
enum ShippingMethod: string
{
    case Express = 'express';
    case LocalCourier = 'local_courier';
    case Freight = 'freight';
    case Pickup = 'pickup';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho hình thức giao hàng.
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
            self::Express      => 'Chuyển phát nhanh (GHN/GHTK/VTP)',
            self::LocalCourier => 'Giao nội thành / Xe máy',
            self::Freight      => 'Chành xe / Xe tải',
            self::Pickup       => 'Khách tự đến lấy tại xưởng',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify cho hình thức giao hàng.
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
            self::Express      => 'primary',
            self::LocalCourier => 'info',
            self::Freight      => 'warning',
            self::Pickup       => 'success',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler đại diện hình thức giao hàng.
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
            self::Express      => 'tabler-plane-departure',
            self::LocalCourier => 'tabler-motorbike',
            self::Freight      => 'tabler-truck',
            self::Pickup       => 'tabler-building-store',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất danh sách option hình thức giao hàng cho UI/API.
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
