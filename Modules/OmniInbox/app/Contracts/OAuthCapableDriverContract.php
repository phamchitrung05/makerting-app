<?php

namespace Modules\OmniInbox\Contracts;

use Modules\OmniInbox\DTOs\ChannelTokenDto;
use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Capability interface cho các nền tảng hỗ trợ OAuth 2.0
 * (Zalo OA, Facebook Meta Login...).
 * =====================================================================
 *
 * Tách riêng khỏi `InboxChannelDriverContract` để các kênh dùng token tĩnh
 * hoặc Website Widget không phải implement rỗng các hàm OAuth.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildOAuthRedirectUrl(InboxChannel $channel, string $state): tạo URL ủy quyền.
 * - exchangeOAuthCode(InboxChannel $channel, string $code, array $params): đổi authorization_code lấy token.
 * - refreshToken(InboxChannel $channel, string $refreshToken): làm mới access token từ refresh token.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, `$state`, `$code`, `$params`, `$refreshToken`.
 * - OUTPUT: URL redirect hoặc `ChannelTokenDto` chứa cặp token mới.
 * =====================================================================
 */
interface OAuthCapableDriverContract
{
    /**
     * CHỨC NĂNG: Sinh URL chuyển hướng sang cổng xác thực OAuth của nền tảng.
     * INPUT: InboxChannel $channel, string $state. OUTPUT: string URL.
     */
    public function buildOAuthRedirectUrl(InboxChannel $channel, string $state): string;

    /**
     * CHỨC NĂNG: Đổi authorization_code nhận từ callback thành cặp Access/Refresh Token.
     * INPUT: InboxChannel $channel, string $code, array<string, mixed> $params.
     * OUTPUT: ChannelTokenDto.
     *
     * @param  array<string, mixed>  $params
     */
    public function exchangeOAuthCode(InboxChannel $channel, string $code, array $params = []): ChannelTokenDto;

    /**
     * CHỨC NĂNG: Gọi nền tảng làm mới Access Token bằng Refresh Token hiện có.
     * INPUT: InboxChannel $channel, string $refreshToken. OUTPUT: ChannelTokenDto.
     */
    public function refreshToken(InboxChannel $channel, string $refreshToken): ChannelTokenDto;
}
