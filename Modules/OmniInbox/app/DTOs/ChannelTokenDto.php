<?php

namespace Modules\OmniInbox\DTOs;

use Carbon\CarbonImmutable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: DTO bất biến lưu thông tin token OAuth sau khi trao đổi
 * hoặc làm mới từ nền tảng ngoài.
 * =====================================================================
 *
 * Được `OAuthCapableDriverContract` trả về và `ChannelTokenService` sử dụng
 * để cập nhật cặp token mã hóa vào `InboxChannel`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(...): khởi tạo DTO chỉ đọc chứa token và thời điểm hết hạn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$accessToken`, `$refreshToken`, thời điểm hết hạn và `$extraCredentials`.
 * - OUTPUT: Readonly `ChannelTokenDto` an toàn truyền giữa các service/driver.
 * =====================================================================
 */
final readonly class ChannelTokenDto
{
    /**
     * CHỨC NĂNG: Khởi tạo DTO chứa bộ thông tin token OAuth của kênh.
     * INPUT: string $accessToken, ?string $refreshToken, ?CarbonImmutable $accessTokenExpiresAt,
     *        ?CarbonImmutable $refreshTokenExpiresAt, array<string, mixed> $extraCredentials.
     * OUTPUT: instance ChannelTokenDto bất biến.
     *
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
