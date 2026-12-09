<?php

namespace Modules\OmniInbox\Drivers\Zalo;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\DTOs\ChannelTokenDto;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Client OAuth v4 PKCE cho kênh Zalo Official Account.
 * =====================================================================
 * Tách toàn bộ luồng ủy quyền Zalo OAuth v4: sinh `code_verifier` PKCE
 * (lưu Cache theo state), dựng URL `/v4/oa/permission`, đổi authorization
 * code lấy Access/Refresh Token và xoay vòng Refresh Token dùng 1 lần.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildOAuthRedirectUrl() : Tạo URL chuyển hướng admin OA kèm PKCE challenge.
 * - exchangeOAuthCode()     : Đổi authorization code + code_verifier sang ChannelTokenDto.
 * - refreshToken()          : Xoay vòng refresh_token 1 lần của Zalo OAuth v4.
 * - requestOAuthToken()     : Gửi form POST tới `/v4/oa/access_token` kèm header secret_key.
 * - mapTokenDto()           : Chuyển JSON response OAuth sang ChannelTokenDto + mốc hết hạn.
 * - generateCodeVerifier()  : Sinh chuỗi PKCE 43 ký tự `[A-Za-z0-9]`.
 * - encodeCodeChallenge()   : Mã hóa Base64URL(SHA-256) của code_verifier.
 * - resolveAppId()          : Lấy app_id từ credentials kênh hoặc OAuthClientApp.
 * - resolveAppSecret()      : Lấy app_secret / oa_secret_key hoặc client_secret giải mã.
 * - resolveRedirectUri()    : Xác định Callback URI (ưu tiên oauthApp->redirect_uri).
 * =====================================================================
 */
class ZaloOaOAuthClient
{
    private const PKCE_CACHE_PREFIX = 'omni-inbox:zalo-pkce:';

    public function __construct(
        protected readonly ChannelTokenService $tokens,
        protected readonly CredentialVault $vault,
    ) {}

    /**
     * CHỨC NĂNG: Tạo URL chuyển hướng admin OA sang màn hình ủy quyền OAuth v4 PKCE của Zalo.
     * INPUT: InboxChannel $channel, string $state.
     * OUTPUT: string URL `https://oauth.zaloapp.com/v4/oa/permission?...`.
     * SIDE EFFECT: Lưu `code_verifier` PKCE vào Cache 15 phút theo `$state`.
     * EXCEPTION: RuntimeException nếu chưa cấu hình Zalo `app_id`.
     */
    public function buildOAuthRedirectUrl(InboxChannel $channel, string $state): string
    {
        $appId = $this->resolveAppId($channel);
        if ($appId === null) {
            throw new RuntimeException('Chưa cấu hình Zalo App ID cho kênh Zalo OA.');
        }

        $cacheKey = self::PKCE_CACHE_PREFIX . $state;
        $codeVerifier = Cache::get($cacheKey);
        if (! is_string($codeVerifier) || strlen($codeVerifier) < 43) {
            $codeVerifier = $this->generateCodeVerifier();
            Cache::put($cacheKey, $codeVerifier, now()->addMinutes(15));
        }

        $codeChallenge = $this->encodeCodeChallenge($codeVerifier);
        $redirectUri = $this->resolveRedirectUri($channel);
        $oauthBase = rtrim((string) config('omniinbox.zalo_oa.oauth_base_url', 'https://oauth.zaloapp.com'), '/');

        return $oauthBase . '/v4/oa/permission?' . http_build_query([
            'app_id'         => $appId,
            'redirect_uri'   => $redirectUri,
            'code_challenge' => $codeChallenge,
            'state'          => $state,
        ]);
    }

    /**
     * CHỨC NĂNG: Đổi Authorization Code lấy OA Access Token (25h) & Refresh Token (3 tháng).
     * INPUT: InboxChannel $channel, string $code, array<string, mixed> $params (code_verifier | state).
     * OUTPUT: ChannelTokenDto.
     * EXCEPTION: RuntimeException nếu thiếu app_id, secret_key, code_verifier hoặc Zalo API lỗi.
     *
     * @param  array<string, mixed>  $params
     */
    public function exchangeOAuthCode(InboxChannel $channel, string $code, array $params = []): ChannelTokenDto
    {
        $appId = $this->resolveAppId($channel);
        $secretKey = $this->resolveAppSecret($channel);
        if ($appId === null || $secretKey === null) {
            throw new RuntimeException('Thiếu Zalo App ID hoặc App Secret / OA Secret Key để đổi token.');
        }

        $codeVerifier = isset($params['code_verifier']) ? trim((string) $params['code_verifier']) : '';
        if ($codeVerifier === '' && ! empty($params['state'])) {
            $cached = Cache::pull(self::PKCE_CACHE_PREFIX . (string) $params['state']);
            $codeVerifier = is_string($cached) ? $cached : '';
        }
        if ($codeVerifier === '') {
            throw new RuntimeException('Thiếu PKCE code_verifier hợp lệ hoặc phiên ủy quyền đã hết hạn.');
        }

        $payload = $this->requestOAuthToken($secretKey, [
            'app_id'        => $appId,
            'code'          => $code,
            'code_verifier' => $codeVerifier,
            'grant_type'    => 'authorization_code',
        ]);

        return $this->mapTokenDto($payload);
    }

    /**
     * CHỨC NĂNG: Làm mới OA Access Token bằng Refresh Token (chỉ dùng 1 lần của Zalo v4).
     * INPUT: InboxChannel $channel, string $refreshToken.
     * OUTPUT: ChannelTokenDto (access_token mới + refresh_token mới vừa xoay vòng).
     * EXCEPTION: RuntimeException nếu thiếu app_id/secret_key hoặc Zalo từ chối refresh.
     */
    public function refreshToken(InboxChannel $channel, string $refreshToken): ChannelTokenDto
    {
        $appId = $this->resolveAppId($channel);
        $secretKey = $this->resolveAppSecret($channel);
        if ($appId === null || $secretKey === null) {
            throw new RuntimeException('Thiếu Zalo App ID hoặc Secret Key để làm mới Access Token.');
        }

        $payload = $this->requestOAuthToken($secretKey, [
            'app_id'        => $appId,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        return $this->mapTokenDto($payload);
    }

    /**
     * CHỨC NĂNG: Gửi form POST tới endpoint OAuth v4 `/v4/oa/access_token` kèm header `secret_key`.
     * INPUT: string $secretKey, array<string, string> $formParams.
     * OUTPUT: array<string, mixed>. EXCEPTION: RuntimeException.
     *
     * @param  array<string, string>  $formParams
     * @return array<string, mixed>
     */
    private function requestOAuthToken(string $secretKey, array $formParams): array
    {
        $timeout = (int) config('omniinbox.zalo_oa.timeout_seconds', 15);
        $oauthBase = rtrim((string) config('omniinbox.zalo_oa.oauth_base_url', 'https://oauth.zaloapp.com'), '/');

        $response = Http::timeout($timeout)
            ->withHeaders(['secret_key' => $secretKey])
            ->asForm()
            ->post($oauthBase . '/v4/oa/access_token', $formParams);

        $json = $response->json();
        if (! $response->successful() || ! is_array($json) || empty($json['access_token'])) {
            $errMsg = is_array($json)
                ? (string) ($json['error_description'] ?? $json['error_name'] ?? $json['message'] ?? ('error ' . ($json['error'] ?? '?')))
                : ('HTTP ' . $response->status());

            throw new RuntimeException("Zalo OAuth v4 thất bại: {$errMsg}");
        }

        return $json;
    }

    /**
     * CHỨC NĂNG: Chuyển JSON response từ `/v4/oa/access_token` sang `ChannelTokenDto` kèm mốc hết hạn.
     * INPUT: array<string, mixed> $payload. OUTPUT: ChannelTokenDto.
     *
     * @param  array<string, mixed>  $payload
     */
    private function mapTokenDto(array $payload): ChannelTokenDto
    {
        $expiresInSeconds = is_numeric($payload['expires_in'] ?? null)
            ? max(60, (int) $payload['expires_in'])
            : 90000;

        $refreshToken = isset($payload['refresh_token']) && is_string($payload['refresh_token'])
            ? trim($payload['refresh_token'])
            : null;

        // Refresh Token Zalo OA v4 có hiệu lực ~3 tháng (90 ngày).
        $refreshExpiresAt = $refreshToken !== null && $refreshToken !== ''
            ? CarbonImmutable::now()->addDays(90)
            : null;

        return new ChannelTokenDto(
            accessToken: (string) $payload['access_token'],
            refreshToken: $refreshToken !== '' ? $refreshToken : null,
            accessTokenExpiresAt: CarbonImmutable::now()->addSeconds($expiresInSeconds),
            refreshTokenExpiresAt: $refreshExpiresAt,
        );
    }

    /**
     * CHỨC NĂNG: Sinh chuỗi PKCE `code_verifier` 43 ký tự `[A-Za-z0-9]` chuẩn Zalo OAuth v4.
     * INPUT: không. OUTPUT: string.
     */
    private function generateCodeVerifier(): string
    {
        return Str::random(43);
    }

    /**
     * CHỨC NĂNG: Mã hóa `code_verifier` thành `code_challenge` dạng Base64URL(SHA-256).
     * INPUT: string $verifier. OUTPUT: string.
     */
    private function encodeCodeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * CHỨC NĂNG: Lấy Zalo App ID từ credentials kênh hoặc từ `OAuthClientApp` liên kết.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveAppId(InboxChannel $channel): ?string
    {
        $fromChannel = $this->tokens->getCredential($channel, 'app_id');
        if ($fromChannel !== null) {
            return $fromChannel;
        }

        $clientId = trim((string) ($channel->oauthApp?->client_id ?? ''));

        return $clientId !== '' ? $clientId : null;
    }

    /**
     * CHỨC NĂNG: Lấy App Secret Key phục vụ đổi/làm mới OAuth token từ credentials hoặc `OAuthClientApp`.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveAppSecret(InboxChannel $channel): ?string
    {
        $fromCreds = $this->tokens->getCredential($channel, 'app_secret')
            ?? $this->tokens->getCredential($channel, 'oa_secret_key');
        if ($fromCreds !== null) {
            return $fromCreds;
        }

        $encrypted = $channel->oauthApp?->client_secret_encrypted;
        if (! is_string($encrypted) || $encrypted === '') {
            return null;
        }

        $decrypted = $this->vault->decrypt($encrypted);

        return $decrypted !== '' ? $decrypted : null;
    }

    /**
     * CHỨC NĂNG: Xác định Callback URI cho OAuth v4 Zalo OA (ưu tiên `oauthApp->redirect_uri`, fallback route nội bộ).
     * INPUT: InboxChannel $channel. OUTPUT: string.
     */
    private function resolveRedirectUri(InboxChannel $channel): string
    {
        $custom = trim((string) ($channel->oauthApp?->redirect_uri ?? ''));
        if ($custom !== '') {
            return $custom;
        }

        return url('/api/v1/admin/omni-inbox/channels/oauth/zalo_oa/callback');
    }
}
