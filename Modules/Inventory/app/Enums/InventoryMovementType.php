<?php

namespace Modules\Inventory\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum loại biến động trên sổ cái Tồn kho (`inventory_movements`).
 * =====================================================================
 */
enum InventoryMovementType: string
{
    case OpeningStock = 'opening_stock';
    case StockIn = 'stock_in';
    case StockOut = 'stock_out';
    case Adjustment = 'adjustment';
    case OrderReserve = 'order_reserve';
    case OrderRelease = 'order_release';
    case OrderDeduct = 'order_deduct';

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Tồn ban đầu',
            self::StockIn      => 'Nhập kho',
            self::StockOut     => 'Xuất kho / Hủy hỏng',
            self::Adjustment   => 'Kiểm kê điều chỉnh',
            self::OrderReserve => 'Giữ chỗ đơn hàng',
            self::OrderRelease => 'Hoàn giữ chỗ hủy/sửa đơn',
            self::OrderDeduct  => 'Xuất bán hoàn thành đơn',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::OpeningStock => 'secondary',
            self::StockIn      => 'success',
            self::StockOut     => 'error',
            self::Adjustment   => 'warning',
            self::OrderReserve => 'info',
            self::OrderRelease => 'primary',
            self::OrderDeduct  => 'success',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::OpeningStock => 'tabler-flag',
            self::StockIn      => 'tabler-arrow-down-left',
            self::StockOut     => 'tabler-arrow-up-right',
            self::Adjustment   => 'tabler-adjustments',
            self::OrderReserve => 'tabler-lock',
            self::OrderRelease => 'tabler-lock-open',
            self::OrderDeduct  => 'tabler-circle-check',
        };
    }

    /**
     * @return list<array<string, string>>
     */
    public static function options(): array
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
