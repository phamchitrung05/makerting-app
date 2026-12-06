<?php

namespace Modules\OmniInbox\Contracts;

use Modules\OmniInbox\DTOs\ChannelTokenDto;
use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Capability interface cho các nền tảng hỗ trợ OAuth 2.0
 * (Zalo OA, Facebook Meta Login...). Tách riêng khỏi contract nhắn tin để
 * các kênh dùng token tĩnh hoặc Website Widget không phải implement rỗng.
 * =====================================================================
 */
interface OAuthCapableDriverContract
{
    public function buildOAuthRedirectUrl(InboxChannel $channel, string $state): string;

    /**
     * @param  array<string, mixed>  $params
     */
    public function exchangeOAuthCode(InboxChannel $channel, string $code, array $params = []): ChannelTokenDto;

    public function refreshToken(InboxChannel $channel, string $refreshToken): ChannelTokenDto;
}
