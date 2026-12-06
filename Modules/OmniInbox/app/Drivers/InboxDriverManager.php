<?php

namespace Modules\OmniInbox\Drivers;

use InvalidArgumentException;
use Modules\OmniInbox\Contracts\InboxChannelDriverContract;
use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ phân giải Driver theo nền tảng cho OmniInbox.
 * =====================================================================
 */
class InboxDriverManager
{
    /** @var array<string, InboxChannelDriverContract> */
    private array $drivers = [];

    public function register(InboxChannelDriverContract $driver): void
    {
        $this->drivers[$driver->platform()] = $driver;
    }

    public function driver(string $platform): InboxChannelDriverContract
    {
        if (! isset($this->drivers[$platform])) {
            throw new InvalidArgumentException("Chưa đăng ký driver OmniInbox cho nền tảng [{$platform}].");
        }

        return $this->drivers[$platform];
    }

    public function forChannel(InboxChannel $channel): InboxChannelDriverContract
    {
        return $this->driver((string) $channel->platform);
    }

    public function supports(string $platform): bool
    {
        return isset($this->drivers[$platform]);
    }

    /** @return list<string> */
    public function supportedPlatforms(): array
    {
        return array_keys($this->drivers);
    }
}
