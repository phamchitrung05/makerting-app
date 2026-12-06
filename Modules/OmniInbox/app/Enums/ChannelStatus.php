<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum trạng thái hoạt động của kênh kết nối (`inbox_channels.status`).
 * =====================================================================
 *
 * Kiểm soát điều kiện cho phép Webhook/AI xử lý tin nhắn và hiển thị cảnh báo
 * sức khỏe kênh trên giao diện quản trị OmniInbox.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn trạng thái tiếng Việt.
 * - values(): trả danh sách giá trị hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case `ChannelStatus`.
 * - OUTPUT: nhãn tiếng Việt và danh sách string hợp lệ.
 * =====================================================================
 */
enum ChannelStatus: string
{
    case Active = 'active';
    case Disconnected = 'disconnected';
    case TokenExpired = 'token_expired';
    case Paused = 'paused';

    /**
     * CHỨC NĂNG: Trả về nhãn hiển thị tiếng Việt cho trạng thái kênh.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Active       => 'Đang hoạt động',
            self::Disconnected => 'Ngắt kết nối',
            self::TokenExpired => 'Token hết hạn',
            self::Paused       => 'Tạm dừng',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ của `ChannelStatus`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
