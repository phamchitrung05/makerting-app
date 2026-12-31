<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại tin thông báo đơn hàng cho khách (`OrderNoticeType`).
 * =====================================================================
 *
 * Gồm 2 loại thông báo:
 * - `completed` : Đơn làm xong.
 * - `delivered` : Đơn đã giao.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): nhãn tiếng Việt hiển thị trên giao diện.
 * - color(): mã màu Vuetify đại diện cho loại thông báo.
 * - options(): danh sách lựa chọn cho giao diện quản trị.
 * =====================================================================
 */
enum OrderNoticeType: string
{
    case Completed = 'completed';
    case Delivered = 'delivered';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt của loại tin thông báo đơn hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Completed => 'Đơn làm xong',
            self::Delivered => 'Đơn đã giao',
        };
    }

    /**
     * CHỨC NĂNG: Mã màu Vuetify cho chip loại tin thông báo.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Completed => 'info',
            self::Delivered => 'success',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách options trả về cho Frontend.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string, color: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $type): array => [
                'value' => $type->value,
                'label' => $type->label(),
                'color' => $type->color(),
            ],
            self::cases(),
        );
    }
}
