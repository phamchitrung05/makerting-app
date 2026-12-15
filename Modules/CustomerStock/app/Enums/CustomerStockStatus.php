<?php

namespace Modules\CustomerStock\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái tồn kho của một lô hàng ký gửi.
 * =====================================================================
 *
 * Các trạng thái:
 * - `in_stock`            : Còn nguyên (chưa xuất đợt nào).
 * - `partially_delivered` : Đang lấy dần (đã xuất một phần, vẫn còn tồn).
 * - `depleted`            : Đã lấy hết (`remaining_qty = 0`).
 * - `cancelled`           : Đã thu hồi / hủy (do đơn hàng bị hủy trước lúc xuất).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / options(): chuẩn hóa metadata hiển thị cho Backend và Vue.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Chuỗi trạng thái lưu trên cột `customer_stocks.status`.
 * - OUTPUT: Nhãn tiếng Việt, màu sắc Vuetify và icon Tabler.
 * =====================================================================
 */
enum CustomerStockStatus: string
{
    case InStock = 'in_stock';
    case PartiallyDelivered = 'partially_delivered';
    case Depleted = 'depleted';
    case Cancelled = 'cancelled';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt của trạng thái kho ký gửi.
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
            self::InStock            => 'Còn nguyên tại xưởng',
            self::PartiallyDelivered => 'Đang lấy dần',
            self::Depleted           => 'Đã lấy hết',
            self::Cancelled          => 'Đã thu hồi / Hủy',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng với trạng thái kho.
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
            self::InStock            => 'success',
            self::PartiallyDelivered => 'info',
            self::Depleted           => 'secondary',
            self::Cancelled          => 'error',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler tương ứng với trạng thái kho.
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
            self::InStock            => 'tabler-packages',
            self::PartiallyDelivered => 'tabler-truck-delivery',
            self::Depleted           => 'tabler-circle-check',
            self::Cancelled          => 'tabler-ban',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất toàn bộ danh sách tùy chọn trạng thái kho cho API/UI.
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
