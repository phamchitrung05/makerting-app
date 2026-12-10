<?php

namespace Modules\OmniInbox\Enums;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Enum các nền tảng tương tác tin nhắn mà OmniInbox hỗ trợ.
 * =====================================================================
 *
 * Cung cấp metadata UI (tên hiển thị, icon Tabler, màu Vuetify) và cờ
 * kiểm tra nền tảng đã triển khai ở Phase 1 cho `InboxChannelController`
 * và `InboxChannelResource`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - label(): tên nền tảng hiển thị cho người dùng.
 * - icon(): tên icon Tabler tương ứng.
 * - color(): màu sắc theme Vuetify tương ứng.
 * - isImplementedInPhase1(): kiểm tra nền tảng đã hỗ trợ kết nối ở Phase 1.
 * - isImplemented(): kiểm tra nền tảng đã sẵn sàng kết nối (Phase 1 Messenger, Phase 2 Zalo OA, Zalo Personal).
 * - values(): danh sách mã nền tảng hợp lệ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : giá trị string hoặc enum case `InboxPlatform`.
 * - OUTPUT: metadata hiển thị UI và danh sách giá trị hợp lệ.
 * =====================================================================
 */
enum InboxPlatform: string
{
    case FacebookMessenger = 'facebook_messenger';
    case ZaloOa = 'zalo_oa';
    case ZaloPersonal = 'zalo_personal';
    case WebWidget = 'web_widget';

    /**
     * CHỨC NĂNG: Trả về tên hiển thị tiếng Anh/quốc tế chuẩn của nền tảng.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return match ($this) {
            self::FacebookMessenger => 'Facebook Messenger',
            self::ZaloOa            => 'Zalo OA',
            self::ZaloPersonal      => 'Zalo Cá nhân',
            self::WebWidget         => 'Website Chat',
        };
    }

    /**
     * CHỨC NĂNG: Trả về tên icon Tabler đại diện cho nền tảng.
     * INPUT: không. OUTPUT: string.
     */
    public function icon(): string
    {
        return match ($this) {
            self::FacebookMessenger => 'tabler-brand-messenger',
            self::ZaloOa            => 'tabler-message-circle-2',
            self::ZaloPersonal      => 'tabler-message-circle-user',
            self::WebWidget         => 'tabler-world-www',
        };
    }

    /**
     * CHỨC NĂNG: Trả về tên màu semantic Vuetify của nền tảng.
     * INPUT: không. OUTPUT: string ('info' | 'primary' | 'success').
     */
    public function color(): string
    {
        return match ($this) {
            self::FacebookMessenger => 'info',
            self::ZaloOa            => 'primary',
            self::ZaloPersonal      => 'primary',
            self::WebWidget         => 'success',
        };
    }

    /**
     * CHỨC NĂNG: Kiểm tra nền tảng đã được cài đặt đầy đủ driver ở Phase 1 hay chưa.
     * INPUT: không. OUTPUT: bool (hiện tại true cho `FacebookMessenger`).
     */
    public function isImplementedInPhase1(): bool
    {
        return $this === self::FacebookMessenger;
    }

    /**
     * CHỨC NĂNG: Kiểm tra nền tảng đã có Driver + UI sẵn sàng kết nối ở bản hiện tại.
     * INPUT: không. OUTPUT: bool (true cho `FacebookMessenger`, `ZaloOa` và `ZaloPersonal`).
     */
    public function isImplemented(): bool
    {
        return in_array($this, [self::FacebookMessenger, self::ZaloOa, self::ZaloPersonal], true);
    }

    /**
     * CHỨC NĂNG: Danh sách mã nền tảng hợp lệ phục vụ validation.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
