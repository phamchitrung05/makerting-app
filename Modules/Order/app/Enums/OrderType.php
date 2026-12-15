<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phân loại hình thức lấy hàng của đơn (`OrderType`).
 * =====================================================================
 *
 * Phân tách rõ quy trình vận hành ngay khi nhân viên lên đơn:
 * - `one_time`    : Hàng lấy 1 lần (giao toàn bộ, không đưa vào kho ký gửi).
 * - `consignment` : Hàng ký gửi (hoàn thành sản xuất tự động nhập kho ký gửi để khách lấy dần).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn hiển thị tiếng Việt.
 * - color(): trả mã màu Vuetify tương ứng.
 * - icon(): trả tên icon Tabler tương ứng.
 * - options(): trả danh sách tùy chọn đầy đủ cho API/Frontend.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị enum chuỗi (`one_time` | `consignment`).
 * - OUTPUT: Metadata hiển thị nhất quán giữa Backend API và Admin Vue.
 * =====================================================================
 */
enum OrderType: string
{
    case OneTime = 'one_time';
    case Consignment = 'consignment';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt của loại đơn hàng.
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
            self::OneTime     => 'Hàng lấy 1 lần',
            self::Consignment => 'Hàng ký gửi',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả mã màu Vuetify cho badge loại đơn hàng.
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
            self::OneTime     => 'secondary',
            self::Consignment => 'primary',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả tên icon Tabler biểu thị loại đơn hàng.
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
            self::OneTime     => 'tabler-package-export',
            self::Consignment => 'tabler-packages',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất toàn bộ danh sách tùy chọn loại đơn cho API/UI.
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
