<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum phương thức xác thực kết nối kênh chat OmniInbox.
 * =====================================================================
 *
 * Dùng khi tạo/cập nhật kênh (`StoreInboxChannelRequest`, `InboxChannel`)
 * để phân biệt kênh dùng Token tĩnh, OAuth 2.0 hay Widget Key công khai.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): trả nhãn hiển thị tiếng Việt cho UI.
 * - values(): trả danh sách giá trị string hợp lệ phục vụ validation.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case `ChannelAuthType`.
 * - OUTPUT: nhãn tiếng Việt hoặc mảng các giá trị hợp lệ.
 * =====================================================================
 */
enum ChannelAuthType: string
{
    case Token = 'token';
    case OAuth = 'oauth';
    case QrSession = 'qr_session';
    case WidgetKey = 'widget_key';

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt cho phương thức xác thực.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::Token     => 'Access Token trực tiếp',
            self::OAuth     => 'OAuth 2.0',
            self::QrSession => 'Quét mã QR (Zalo Cá nhân)',
            self::WidgetKey => 'Widget Key (Public Site)',
        };
    }

    /**
     * CHỨC NĂNG: Danh sách giá trị string hợp lệ phục vụ Rule::in().
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
