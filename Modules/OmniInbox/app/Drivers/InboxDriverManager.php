<?php

namespace Modules\OmniInbox\Drivers;

use InvalidArgumentException;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải Driver theo nền tảng cho OmniInbox.
 * =====================================================================
 *
 * Đăng ký tại `OmniInboxServiceProvider` dưới dạng singleton để quản lý và
 * resolve đúng implementation `InboxChannelDriverContract` (Facebook Messenger,
 * Zalo OA, Web Widget...) theo trường `platform` của kênh.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - register(InboxChannelDriverContract $driver): đăng ký một driver mới theo mã platform.
 * - driver(string $platform): lấy driver tương ứng hoặc ném InvalidArgumentException.
 * - forChannel(InboxChannel $channel): lấy driver theo thuộc tính `platform` của kênh.
 * - supports(string $platform): kiểm tra nền tảng đã có driver đăng ký chưa.
 * - supportedPlatforms(): liệt kê các mã nền tảng đã được đăng ký.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : instance `InboxChannelDriverContract`, mã `$platform` hoặc `InboxChannel`.
 * - OUTPUT: `InboxChannelDriverContract` tương ứng, bool hoặc danh sách mã nền tảng.
 * =====================================================================
 */
class InboxDriverManager
{
    /** @var array<string, InboxChannelDriverContract> */
    private array $drivers = [];

    /**
     * CHỨC NĂNG: Đăng ký một driver vào registry theo mã platform trả về từ `$driver->platform()`.
     * INPUT: InboxChannelDriverContract $driver.
     * OUTPUT: void. SIDE EFFECT: ghi vào mảng nội bộ `$this->drivers`.
     */
    public function register(InboxChannelDriverContract $driver): void
    {
        $this->drivers[$driver->platform()] = $driver;
    }

    /**
     * CHỨC NĂNG: Lấy driver tương ứng với mã nền tảng yêu cầu.
     * INPUT: string $platform.
     * OUTPUT: InboxChannelDriverContract.
     * EXCEPTION: InvalidArgumentException nếu nền tảng chưa được đăng ký.
     */
    public function driver(string $platform): InboxChannelDriverContract
    {
        if (! isset($this->drivers[$platform])) {
            throw new InvalidArgumentException("Chưa đăng ký driver OmniInbox cho nền tảng [{$platform}].");
        }

        return $this->drivers[$platform];
    }

    /**
     * CHỨC NĂNG: Lấy driver phù hợp với kênh kết nối truyền vào.
     * INPUT: InboxChannel $channel.
     * OUTPUT: InboxChannelDriverContract.
     * EXCEPTION: InvalidArgumentException nếu `$channel->platform` chưa hỗ trợ.
     */
    public function forChannel(InboxChannel $channel): InboxChannelDriverContract
    {
        return $this->driver((string) $channel->platform);
    }

    /**
     * CHỨC NĂNG: Kiểm tra xem một mã nền tảng đã được đăng ký driver hay chưa.
     * INPUT: string $platform. OUTPUT: bool.
     */
    public function supports(string $platform): bool
    {
        return isset($this->drivers[$platform]);
    }

    /**
     * CHỨC NĂNG: Trả về danh sách các mã nền tảng hiện đang có driver.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function supportedPlatforms(): array
    {
        return array_keys($this->drivers);
    }
}
