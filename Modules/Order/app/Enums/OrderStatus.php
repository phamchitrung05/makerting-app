<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái vòng đời đơn hàng trong module Order.
 * =====================================================================
 *
 * Gồm 5 trạng thái chính:
 * - `draft`      : Đơn nháp (chưa chốt/chưa giữ chỗ tồn kho, dùng cho AI lên đơn nháp chờ duyệt).
 * - `pending`    : Đơn mới.
 * - `processing` : Đang xử lý.
 * - `completed`  : Hoàn thành.
 * - `cancelled`  : Đã hủy.
 * =====================================================================
 */
enum OrderStatus: string
{
    case Draft = 'draft';
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi trạng thái từ DB/legacy sang đúng enum hiện hành.
     * INPUT: ?string $value. OUTPUT: self.
     */
    public static function normalize(?string $value): self
    {
        return match ((string) $value) {
            'draft'                                               => self::Draft,
            'processing', 'confirmed', 'in_production', 'shipping' => self::Processing,
            'completed'                                           => self::Completed,
            'cancelled'                                           => self::Cancelled,
            default                                               => self::Pending,
        };
    }

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt của trạng thái đơn hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Draft      => 'Đơn nháp',
            self::Pending    => 'Đơn mới',
            self::Processing => 'Đang xử lý',
            self::Completed  => 'Hoàn thành',
            self::Cancelled  => 'Đã hủy',
        };
    }

    /**
     * CHỨC NĂNG: Mã màu Vuetify cho từng trạng thái đơn.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Draft      => 'secondary',
            self::Pending    => 'warning',
            self::Processing => 'info',
            self::Completed  => 'success',
            self::Cancelled  => 'error',
        };
    }

    /**
     * CHỨC NĂNG: Icon Tabler tương ứng cho UI/KPI.
     * INPUT: không. OUTPUT: string.
     */
    public function icon(): string
    {
        return match ($this) {
            self::Draft      => 'tabler-file-pencil',
            self::Pending    => 'tabler-clock',
            self::Processing => 'tabler-settings',
            self::Completed  => 'tabler-circle-check',
            self::Cancelled  => 'tabler-circle-x',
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
