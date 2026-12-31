<?php

namespace Modules\Order\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái xử lý tin thông báo đơn hàng (`OrderNoticeStatus`).
 * =====================================================================
 *
 * Gồm 6 trạng thái vòng đời:
 * - `scheduled`         : Chờ soạn (đang trong thời gian trễ trước khi soạn).
 * - `awaiting_approval` : Chờ shop gửi (đã soạn sẵn nội dung, chờ nhân viên bấm gửi/hủy).
 * - `sent`              : Đã gửi.
 * - `cancelled`         : Đã hủy gửi.
 * - `superseded`        : Đã thay bằng tin Đã giao.
 * - `skipped`           : Bỏ qua (đơn hủy, hoàn tiền hoặc mất liên kết hội thoại).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): nhãn tiếng Việt hiển thị trên giao diện.
 * - color(): mã màu Vuetify của trạng thái.
 * - options(): danh sách lựa chọn cho giao diện quản trị.
 * =====================================================================
 */
enum OrderNoticeStatus: string
{
    case Scheduled = 'scheduled';
    case AwaitingApproval = 'awaiting_approval';
    case Sent = 'sent';
    case Cancelled = 'cancelled';
    case Superseded = 'superseded';
    case Skipped = 'skipped';

    /**
     * CHỨC NĂNG: Nhãn tiếng Việt của trạng thái tin thông báo đơn hàng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Scheduled        => 'Chờ soạn',
            self::AwaitingApproval => 'Chờ shop gửi',
            self::Sent             => 'Đã gửi',
            self::Cancelled        => 'Đã hủy gửi',
            self::Superseded       => 'Đã thay bằng tin Đã giao',
            self::Skipped          => 'Bỏ qua',
        };
    }

    /**
     * CHỨC NĂNG: Mã màu Vuetify tương ứng với trạng thái tin thông báo.
     * INPUT: không. OUTPUT: string.
     */
    public function color(): string
    {
        return match ($this) {
            self::Scheduled        => 'info',
            self::AwaitingApproval => 'warning',
            self::Sent             => 'success',
            self::Cancelled        => 'secondary',
            self::Superseded       => 'secondary',
            self::Skipped          => 'secondary',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách options trả về cho Frontend.
     * INPUT: không. OUTPUT: array<int, array{value: string, label: string, color: string}>.
     */
    public static function options(): array
    {
        return array_map(
            static fn (self $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
                'color' => $status->color(),
            ],
            self::cases(),
        );
    }
}
