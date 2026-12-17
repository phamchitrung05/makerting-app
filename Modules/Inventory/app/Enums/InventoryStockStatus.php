<?php

namespace Modules\Inventory\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái tồn kho khả dụng (`in_stock`, `low_stock`, `out_of_stock`).
 * =====================================================================
 */
enum InventoryStockStatus: string
{
    case InStock = 'in_stock';
    case LowStock = 'low_stock';
    case OutOfStock = 'out_of_stock';

    public function label(): string
    {
        return match ($this) {
            self::InStock    => 'Còn hàng',
            self::LowStock   => 'Sắp hết hàng',
            self::OutOfStock => 'Hết hàng',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::InStock    => 'success',
            self::LowStock   => 'warning',
            self::OutOfStock => 'error',
        };
    }

    public function icon(): string
    {
        return match ($this) {
            self::InStock    => 'tabler-circle-check',
            self::LowStock   => 'tabler-alert-triangle',
            self::OutOfStock => 'tabler-circle-x',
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
