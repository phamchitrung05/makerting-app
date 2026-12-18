<?php

namespace Modules\Shipping\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái phiếu giao hàng (`ShipmentStatus`).
 * =====================================================================
 *
 * Gồm 2 trạng thái chính:
 * - `pending`   : Chưa giao (chưa trừ kho ký gửi).
 * - `delivered` : Đã giao (đã xuất/trừ kho ký gửi).
 * =====================================================================
 */
enum ShipmentStatus: string
{
    case Pending = 'pending';
    case Delivered = 'delivered';

    /**
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho trạng thái phiếu giao.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending   => 'Chưa giao',
            self::Delivered => 'Đã giao',
        };
    }

    /**
     * CHỨC NĂNG: Trả màu Vuetify tương ứng trạng thái phiếu giao.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending   => 'warning',
            self::Delivered => 'success',
        };
    }

    /**
     * CHỨC NĂNG: Trả icon Tabler đại diện cho trạng thái phiếu giao.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Pending   => 'tabler-clock',
            self::Delivered => 'tabler-circle-check',
        };
    }

    /**
     * CHỨC NĂNG: Kiểm tra trạng thái này đã xuất/giữ hàng ra khỏi kho ký gửi hay chưa.
     */
    public function isStockHolding(): bool
    {
        return $this === self::Delivered;
    }

    /**
     * CHỨC NĂNG: Xuất danh sách option trạng thái cho dropdown UI/API.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function toOptions(): array
    {
        return array_map(
            static fn (self $case): array => [
                'value'            => $case->value,
                'label'            => $case->label(),
                'color'            => $case->color(),
                'icon'             => $case->icon(),
                'is_stock_holding' => $case->isStockHolding(),
            ],
            self::cases(),
        );
    }
}
