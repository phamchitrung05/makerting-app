<?php

namespace Modules\Shipping\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại phiếu giao hàng (`consignment_dispatch` | `direct_order`).
 * =====================================================================
 *
 * Phân biệt phiếu xuất từng đợt từ Kho hàng ký gửi với phiếu giao thẳng
 * cho đơn lấy 1 lần (không đi qua `CustomerStock`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / toOptions().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị chuỗi `consignment_dispatch` hoặc `direct_order`.
 * - OUTPUT: Metadata hiển thị nhãn/màu/icon và option cho UI.
 * =====================================================================
 */
enum ShipmentType: string
{
    case ConsignmentDispatch = 'consignment_dispatch';
    case DirectOrder = 'direct_order';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho loại phiếu giao.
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
            self::ConsignmentDispatch => 'Xuất từ kho ký gửi',
            self::DirectOrder         => 'Giao đơn lấy 1 lần',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng với loại phiếu giao.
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
            self::ConsignmentDispatch => 'primary',
            self::DirectOrder         => 'secondary',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler đại diện cho loại phiếu giao.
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
            self::ConsignmentDispatch => 'tabler-packages',
            self::DirectOrder         => 'tabler-package-export',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất danh sách option chuẩn cho dropdown UI/API.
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
