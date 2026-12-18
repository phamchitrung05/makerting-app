<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái giao hàng tổng hợp của đơn hàng (`OrderDeliveryStatus`).
 * =====================================================================
 *
 * Gồm 3 trạng thái chính:
 * - `not_delivered` : Chưa giao.
 * - `partial`       : Giao 1 phần.
 * - `delivered`     : Đã giao.
 * =====================================================================
 */
enum OrderDeliveryStatus: string
{
    case NotDelivered = 'not_delivered';
    case Partial = 'partial';
    case Delivered = 'delivered';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt của trạng thái giao hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::NotDelivered => 'Chưa giao',
            self::Partial      => 'Giao 1 phần',
            self::Delivered    => 'Đã giao',
        };
    }

    /**
     * CHỨC NĂNG: Mã màu Vuetify cho chip trạng thái giao hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::NotDelivered => 'warning',
            self::Partial      => 'info',
            self::Delivered    => 'success',
        };
    }

    /**
     * CHỨC NĂNG: Icon Tabler đại diện cho trạng thái giao hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function icon(): string
    {
        return match ($this) {
            self::NotDelivered => 'tabler-clock',
            self::Partial      => 'tabler-truck-delivery',
            self::Delivered    => 'tabler-circle-check',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách options trả về cho Frontend & Bộ lọc.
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
