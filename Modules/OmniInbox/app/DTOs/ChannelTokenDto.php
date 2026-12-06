<?php

namespace Modules\OmniInbox\DTOs;

use Carbon\CarbonImmutable;

/**
 * CHỨC NĂNG: DTO lưu thông tin token OAuth sau khi trao đổi / làm mới từ nền tảng.
 */
final readonly class ChannelTokenDto
{
    /**
     * @param  array<string, mixed>  $extraCredentials
     */
    public function __construct(
        public string $accessToken,
        public ?string $refreshToken = null,
        public ?CarbonImmutable $accessTokenExpiresAt = null,
        public ?CarbonImmutable $refreshTokenExpiresAt = null,
        public array $extraCredentials = [],
    ) {}
}
