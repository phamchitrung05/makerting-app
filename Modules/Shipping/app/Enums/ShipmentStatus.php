<?php

namespace Modules\Shipping\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái vòng đời phiếu xuất/giao hàng (`ShipmentStatus`).
 * =====================================================================
 *
 * Quản lý 6 trạng thái của phiếu giao hàng và phân nhóm nghiệp vụ:
 * - Nhóm giữ/đã trừ kho (`isStockHolding()`): `dispatched`, `shipping`, `delivered`.
 * - Nhóm hoàn kho khi hủy/trả (`isRestorableTerminal()`): `returned`, `cancelled`.
 * - Trạng thái chờ (`pending`): chưa xuất kho, được phép chỉnh sửa danh sách hàng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label() / color() / icon() / isStockHolding() / isRestorableTerminal() / toOptions().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Giá trị enum trạng thái phiếu giao.
 * - OUTPUT: Quy tắc trừ/hoàn kho và metadata hiển thị UI.
 * =====================================================================
 */
enum ShipmentStatus: string
{
    case Pending = 'pending';
    case Dispatched = 'dispatched';
    case Shipping = 'shipping';
    case Delivered = 'delivered';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả nhãn tiếng Việt cho trạng thái phiếu giao.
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
            self::Pending    => 'Chờ xuất kho',
            self::Dispatched => 'Đã xuất kho',
            self::Shipping   => 'Đang vận chuyển',
            self::Delivered  => 'Đã giao khách',
            self::Returned   => 'Hoàn về xưởng',
            self::Cancelled  => 'Đã hủy phiếu',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả màu Vuetify tương ứng trạng thái phiếu giao.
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
            self::Pending    => 'warning',
            self::Dispatched => 'primary',
            self::Shipping   => 'info',
            self::Delivered  => 'success',
            self::Returned   => 'secondary',
            self::Cancelled  => 'error',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả icon Tabler đại diện cho trạng thái phiếu giao.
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
            self::Pending    => 'tabler-clock',
            self::Dispatched => 'tabler-box-seam',
            self::Shipping   => 'tabler-truck-delivery',
            self::Delivered  => 'tabler-circle-check',
            self::Returned   => 'tabler-rotate-clockwise',
            self::Cancelled  => 'tabler-circle-x',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra trạng thái này có thuộc nhóm đã/đang giữ hàng đã xuất kho hay không.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: bool (`true` nếu là `dispatched`, `shipping`, `delivered`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function isStockHolding(): bool
    {
        return in_array($this, [self::Dispatched, self::Shipping, self::Delivered], true);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra trạng thái có kích hoạt hoàn kho nếu trước đó đã trừ kho hay không.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: bool (`true` nếu là `returned` hoặc `cancelled`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function isRestorableTerminal(): bool
    {
        return in_array($this, [self::Returned, self::Cancelled], true);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xuất danh sách option trạng thái cho dropdown UI/API.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public static function toOptions(): array
    {
        return array_map(
            fn (self $case) => [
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
