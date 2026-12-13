<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái vòng đời đơn hàng trong module Order.
 * =====================================================================
 *
 * Các trạng thái:
 * - `pending`       : Chờ xác nhận.
 * - `confirmed`     : Đã xác nhận.
 * - `in_production` : Đang sản xuất / in ấn.
 * - `shipping`      : Đang giao hàng.
 * - `completed`     : Hoàn thành.
 * - `cancelled`     : Đã hủy.
 * =====================================================================
 */
enum OrderStatus: string
{
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case InProduction = 'in_production';
    case Shipping = 'shipping';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt của trạng thái đơn hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Pending      => 'Chờ xác nhận',
            self::Confirmed    => 'Đã xác nhận',
            self::InProduction => 'Đang sản xuất',
            self::Shipping     => 'Đang giao hàng',
            self::Completed    => 'Hoàn thành',
            self::Cancelled    => 'Đã hủy',
        };
    }

    /**
     * CHỨC NĂNG: Mã màu Vuetify cho từng trạng thái đơn.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Pending      => 'warning',
            self::Confirmed    => 'info',
            self::InProduction => 'primary',
            self::Shipping     => 'info',
            self::Completed    => 'success',
            self::Cancelled    => 'error',
        };
    }

    /**
     * CHỨC NĂNG: Icon Tabler tương ứng cho UI/KPI.
     * INPUT: không. OUTPUT: string.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Pending      => 'tabler-clock',
            self::Confirmed    => 'tabler-checklist',
            self::InProduction => 'tabler-printer',
            self::Shipping     => 'tabler-truck-delivery',
            self::Completed    => 'tabler-circle-check',
            self::Cancelled    => 'tabler-circle-x',
        };
    }

    /**
     * CHỨC NĂNG: Xuất toàn bộ danh sách tùy chọn trạng thái đơn hàng cho API/UI.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string, color: string, icon: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
                'color' => $status->color(),
                'icon'  => $status->icon(),
            ],
            self::cases(),
        );
    }
}
