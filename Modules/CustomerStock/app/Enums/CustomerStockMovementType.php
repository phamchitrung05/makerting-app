<?php

namespace Modules\CustomerStock\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum loại biến động trên sổ cái kho ký gửi (`customer_stock_movements`).
 * =====================================================================
 *
 * Phân loại dòng biến động `+ / -`:
 * - `stock_in`   : Nhập kho ký gửi khi đơn hàng hoàn thành sản xuất.
 * - `stock_out`  : Xuất kho giao khách theo đợt vận chuyển.
 * - `return_in`  : Hoàn nhập lại kho khi phiếu giao bị hủy / hoàn trả.
 * - `adjustment` : Kiểm kê điều chỉnh thủ công (bù thêm / trừ hao hụt / thu hồi).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / options(): metadata cho API & giao diện lịch sử sổ cái.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị chuỗi lưu trên cột `customer_stock_movements.type`.
 * - OUTPUT: Nhãn, màu sắc, icon hiển thị lịch sử biến động tồn kho.
 * =====================================================================
 */
enum CustomerStockMovementType: string
{
    case StockIn = 'stock_in';
    case StockOut = 'stock_out';
    case ReturnIn = 'return_in';
    case Adjustment = 'adjustment';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt của loại biến động kho.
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
            self::StockIn    => 'Nhập kho ký gửi',
            self::StockOut   => 'Xuất giao cho khách',
            self::ReturnIn   => 'Hoàn nhập kho',
            self::Adjustment => 'Kiểm kê / Điều chỉnh',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng loại biến động.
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
            self::StockIn    => 'success',
            self::StockOut   => 'primary',
            self::ReturnIn   => 'info',
            self::Adjustment => 'warning',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler tương ứng loại biến động.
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
            self::StockIn    => 'tabler-arrow-down-left',
            self::StockOut   => 'tabler-arrow-up-right',
            self::ReturnIn   => 'tabler-rotate-clockwise',
            self::Adjustment => 'tabler-adjustments',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất toàn bộ danh sách tùy chọn biến động kho cho API/UI.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<int, array{value: string, label: string, color: string, icon: string}>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
                'color' => $type->color(),
                'icon'  => $type->icon(),
            ],
            self::cases(),
        );
    }
}
