<?php

namespace Modules\VisualStyle\Drivers\Pinterest;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Modules\Settings\Services\ModularSettingsService;
use Modules\VisualStyle\Models\VisualPinterestConnection;
use Modules\VisualStyle\Settings\PinterestSettings;
use RuntimeException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Client OAuth2 & quản lý cấu hình Pinterest API v5
 * (`PinterestV5OAuthClient`).
 * =====================================================================
 *
 * Đồng bộ kiến trúc với Google Drive (`Modules/Media`):
 * - Ưu tiên đọc cấu hình đã mã hóa từ bảng `settings` (`PinterestSettings`,
 *   nhập trực tiếp trên Tab **Cài đặt › Pinterest & Chất liệu**), tự động
 *   fallback về `.env` (`config('visualstyle.pinterest.*')`) khi DB để trống.
 * - Hỗ trợ song song 2 chế độ xác thực:
 *   1. `oauth2`       : App ID + App Secret + OAuth Authorize/Callback/Refresh.
 *   2. `access_token` : Personal Access Token dán trực tiếp từ Pinterest Portal.
 */
class PinterestV5OAuthClient
{
    private const STATE_CACHE_PREFIX = 'visual_pinterest_oauth_state:';
    private const STATE_TTL_SECONDS  = 900;

    /**
     * CHỨC NĂNG: Hợp nhất cấu hình runtime từ `PinterestSettings` (DB) -> `.env` -> `$overrides`.
     *
     * @param  array<string, mixed>  $overrides
     * @return array{
     *   enabled: bool,
     *   auth_mode: string,
     *   app_id: string,
     *   app_secret: string,
     *   redirect_uri: string,
     *   access_token: string,
     *   scopes: list<string>,
     *   sync_max_pins: int,
     *   include_secret_boards: bool
     * }
     */
    public function resolveRuntimeConfig(array $overrides = []): array
    {
        $db = $this->readSettingsFromDb();

        $authMode = $this->pickString($overrides['pinterest_auth_mode'] ?? null)
            ?? $this->pickString($db['pinterest_auth_mode'] ?? null)
            ?? 'oauth2';
        if (! in_array($authMode, ['oauth2', 'access_token'], true)) {
            $authMode = 'oauth2';
        }

        $appId = $this->pickString($overrides['pinterest_app_id'] ?? null)
            ?? $this->pickString($db['pinterest_app_id'] ?? null)
            ?? trim((string) config('visualstyle.pinterest.app_id', ''));

        $appSecret = $this->pickString($overrides['pinterest_app_secret'] ?? null)
            ?? $this->pickString($db['pinterest_app_secret'] ?? null)
            ?? trim((string) config('visualstyle.pinterest.app_secret', ''));

        $accessToken = $this->pickString($overrides['pinterest_access_token'] ?? null)
            ?? $this->pickString($db['pinterest_access_token'] ?? null)
            ?? '';

        $redirectUri = $this->pickString($overrides['pinterest_redirect_uri'] ?? null)
            ?? $this->pickString($db['pinterest_redirect_uri'] ?? null)
            ?? trim((string) config('visualstyle.pinterest.redirect_uri', ''));
        if ($redirectUri === '') {
            $redirectUri = url('/api/v1/admin/visual-style/pinterest/callback');
        }

        $rawScopes = $this->pickString($overrides['pinterest_scopes'] ?? null)
            ?? $this->pickString($db['pinterest_scopes'] ?? null)
            ?? (string) config(
                'visualstyle.pinterest.scopes',
                'user_accounts:read,boards:read,boards:read_secret,pins:read,pins:read_secret',
            );
        $scopes = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $rawScopes) ?: []))));

        $includeSecret = array_key_exists('pinterest_include_secret_boards', $overrides)
            ? (bool) $overrides['pinterest_include_secret_boards']
            : (array_key_exists('pinterest_include_secret_boards', $db)
                ? (bool) $db['pinterest_include_secret_boards']
                : true);

        if (! $includeSecret) {
            $scopes = array_values(array_filter(
                $scopes,
                static fn (string $s): bool => ! str_ends_with($s, ':read_secret'),
            ));
        }

        $syncMaxPins = isset($overrides['pinterest_sync_max_pins']) && is_numeric($overrides['pinterest_sync_max_pins'])
            ? (int) $overrides['pinterest_sync_max_pins']
            : (isset($db['pinterest_sync_max_pins']) && is_numeric($db['pinterest_sync_max_pins'])
                ? (int) $db['pinterest_sync_max_pins']
                : (int) config('visualstyle.pinterest.sync_max_pins', 120));

        $enabled = array_key_exists('pinterest_enabled', $overrides)
            ? (bool) $overrides['pinterest_enabled']
            : (array_key_exists('pinterest_enabled', $db)
                ? (bool) $db['pinterest_enabled']
                : ($appId !== '' || $accessToken !== ''));

        return [
            'enabled'               => $enabled,
            'auth_mode'             => $authMode,
            'app_id'                => $appId,
            'app_secret'            => $appSecret,
            'redirect_uri'          => $redirectUri,
            'access_token'          => $accessToken,
            'scopes'                => $scopes,
            'sync_max_pins'         => max(10, min(300, $syncMaxPins)),
            'include_secret_boards' => $includeSecret,
        ];
    }

    /** CHỨC NĂNG: Cho biết đã đủ khóa cho chế độ kết nối đang chọn chưa. */
    public function isConfigured(array $overrides = []): bool
    {
        $cfg = $this->resolveRuntimeConfig($overrides);

        return $cfg['auth_mode'] === 'access_token'
            ? $cfg['access_token'] !== ''
            : ($cfg['app_id'] !== '' && $cfg['app_secret'] !== '');
    }

    /** CHỨC NĂNG: Cho biết đã có đủ App ID và App Secret chưa. */
    public function isOAuthAppConfigured(array $overrides = []): bool
    {
        $cfg = $this->resolveRuntimeConfig($overrides);

        return $cfg['app_id'] !== '' && $cfg['app_secret'] !== '';
    }

    /** CHỨC NĂNG: Trả Redirect URI đang áp dụng. */
    public function redirectUri(array $overrides = []): string
    {
        return $this->resolveRuntimeConfig($overrides)['redirect_uri'];
    }

    /**
     * CHỨC NĂNG: Sinh URL chuyển hướng người dùng sang trang cấp quyền Pinterest OAuth2.
     *
     * @return array{authorize_url: string, state: string, redirect_uri: string, scopes: list<string>}
     */
    public function issueAuthorizeUrl(?int $userId = null, ?string $returnPath = null): array
    {
        $cfg = $this->resolveRuntimeConfig();
        if ($cfg['app_id'] === '' || $cfg['app_secret'] === '') {
            throw new RuntimeException(
                'Chưa cấu hình Pinterest App ID / App Secret. Vui lòng nhập tại Cài đặt › Pinterest & Chất liệu trước khi kết nối OAuth 2.0.',
            );
        }

        $nonce = bin2hex(random_bytes(20));
        $state = $nonce . '.' . $this->signNonce($nonce);
        $safeReturnPath = $this->sanitizeRelativeReturnPath($returnPath);

        Cache::put(
            self::STATE_CACHE_PREFIX . $nonce,
            [
                'user_id'     => $userId,
                'return_path' => $safeReturnPath,
                'issued_at'   => time(),
            ],
            now()->addSeconds(self::STATE_TTL_SECONDS),
        );

        $baseAuthorize = rtrim((string) config('visualstyle.pinterest.oauth_authorize_url', 'https://www.pinterest.com/oauth/'), '/');
        $query = http_build_query([
            'client_id'     => $cfg['app_id'],
            'redirect_uri'  => $cfg['redirect_uri'],
            'response_type' => 'code',
            'scope'         => implode(',', $cfg['scopes']),
            'state'         => $state,
        ]);

        return [
            'authorize_url' => "{$baseAuthorize}/?{$query}",
            'state'         => $state,
            'redirect_uri'  => $cfg['redirect_uri'],
            'scopes'        => $cfg['scopes'],
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra chữ ký HMAC và tiêu hủy 1 lần `state` từ callback OAuth2.
     *
     * @return array{user_id: ?int, return_path: string}
     */
    public function consumeState(string $rawState): array
    {
        $trimmed = trim($rawState);
        if ($trimmed === '' || ! str_contains($trimmed, '.')) {
            throw new InvalidArgumentException('Tham số state OAuth Pinterest không hợp lệ.');
        }

        [$nonce, $sig] = explode('.', $trimmed, 2);
        if ($nonce === '' || ! hash_equals($this->signNonce($nonce), $sig)) {
            throw new InvalidArgumentException('Chữ ký state OAuth Pinterest không khớp (CSRF protection).');
        }

        $payload = Cache::pull(self::STATE_CACHE_PREFIX . $nonce);
        if (! is_array($payload)) {
            throw new InvalidArgumentException('Phiên ủy quyền OAuth Pinterest đã hết hạn hoặc đã được sử dụng.');
        }

        return [
            'user_id'     => isset($payload['user_id']) ? (int) $payload['user_id'] : null,
            'return_path' => $this->sanitizeRelativeReturnPath($payload['return_path'] ?? null),
        ];
    }

    /**
     * CHỨC NĂNG: Đổi `code` lấy cặp `access_token` & `refresh_token` qua `POST /v5/oauth/token`.
     *
     * @return array{
     *   access_token: string,
     *   refresh_token: ?string,
     *   expires_in: ?int,
     *   refresh_token_expires_in: ?int,
     *   scopes: list<string>
     * }
     */
    public function exchangeCode(string $code, ?string $redirectUri = null): array
    {
        $cfg = $this->resolveRuntimeConfig();
        if ($cfg['app_id'] === '' || $cfg['app_secret'] === '') {
            throw new RuntimeException('Chưa cấu hình Pinterest App ID / App Secret.');
        }

        $cleanCode = trim($code);
        if ($cleanCode === '') {
            throw new InvalidArgumentException('Mã ủy quyền (authorization code) Pinterest trống.');
        }

        $response = Http::withBasicAuth($cfg['app_id'], $cfg['app_secret'])
            ->asForm()
            ->connectTimeout(5)
            ->timeout($this->timeout())
            ->post($this->apiBaseUrl() . '/oauth/token', [
                'grant_type'   => 'authorization_code',
                'code'         => $cleanCode,
                'redirect_uri' => $redirectUri ?: $cfg['redirect_uri'],
            ]);

        $body = is_array($response->json()) ? $response->json() : [];
        if (! $response->successful() || empty($body['access_token'])) {
            $err = (string) ($body['error_description'] ?? $body['message'] ?? $body['error'] ?? ('HTTP ' . $response->status()));
            throw new RuntimeException("Pinterest OAuth đổi token thất bại: {$err}");
        }

        return $this->parseTokenPayload($body);
    }

    /**
     * CHỨC NĂNG: Đảm bảo kết nối có `access_token` còn hạn; ưu tiên token trực tiếp
     * trong Settings nếu đang bật `auth_mode = access_token`, hoặc tự gọi `refresh_token`.
     */
    public function ensureValidAccessToken(VisualPinterestConnection $connection): string
    {
        if ($connection->status === VisualPinterestConnection::STATUS_REVOKED) {
            throw new RuntimeException('Kết nối Pinterest đã bị ngắt. Vui lòng kết nối lại tài khoản.');
        }

        $cfg = $this->resolveRuntimeConfig();
        if ($cfg['auth_mode'] === 'access_token' && $cfg['access_token'] !== '') {
            return $cfg['access_token'];
        }

        $currentToken = trim((string) ($connection->access_token_encrypted ?? ''));
        if ($currentToken !== '' && ! $connection->isTokenExpiringSoon()) {
            return $currentToken;
        }

        $refreshToken = trim((string) ($connection->refresh_token_encrypted ?? ''));
        if ($refreshToken === '') {
            $connection->update(['status' => VisualPinterestConnection::STATUS_EXPIRED]);
            throw new RuntimeException('Access token Pinterest đã hết hạn và không có refresh token để gia hạn.');
        }

        if ($cfg['app_id'] === '' || $cfg['app_secret'] === '') {
            throw new RuntimeException('Thiếu Pinterest App ID / App Secret để gia hạn refresh token.');
        }

        $response = Http::withBasicAuth($cfg['app_id'], $cfg['app_secret'])
            ->asForm()
            ->connectTimeout(5)
            ->timeout($this->timeout())
            ->post($this->apiBaseUrl() . '/oauth/token', [
                'grant_type'    => 'refresh_token',
                'refresh_token' => $refreshToken,
            ]);

        $body = is_array($response->json()) ? $response->json() : [];
        if (! $response->successful() || empty($body['access_token'])) {
            $connection->update(['status' => VisualPinterestConnection::STATUS_EXPIRED]);
            $err = (string) ($body['error_description'] ?? $body['message'] ?? $body['error'] ?? ('HTTP ' . $response->status()));
            throw new RuntimeException("Không gia hạn được token Pinterest: {$err}");
        }

        $parsed = $this->parseTokenPayload($body);
        $patch = [
            'access_token_encrypted' => $parsed['access_token'],
            'token_expires_at'       => $parsed['expires_in'] ? now()->addSeconds($parsed['expires_in']) : null,
            'status'                 => VisualPinterestConnection::STATUS_ACTIVE,
        ];
        if ($parsed['refresh_token'] !== null && $parsed['refresh_token'] !== '') {
            $patch['refresh_token_encrypted'] = $parsed['refresh_token'];
        }
        if ($parsed['refresh_token_expires_in'] !== null) {
            $patch['refresh_token_expires_at'] = now()->addSeconds($parsed['refresh_token_expires_in']);
        }
        if ($parsed['scopes'] !== []) {
            $patch['scopes_json'] = $parsed['scopes'];
        }
        $connection->update($patch);

        return $parsed['access_token'];
    }

    /** @return array<string, mixed> */
    private function readSettingsFromDb(): array
    {
        try {
            if (! Schema::hasTable('settings')) {
                return [];
            }
            $registered = (array) config('settings.settings', []);
            if (! in_array(PinterestSettings::class, $registered, true)) {
                config(['settings.settings' => array_merge($registered, [PinterestSettings::class])]);
            }

            try {
                $settings = new PinterestSettings();
                $settings->refresh();

                return $settings->toArray();
            } catch (MissingSettings) {
                if (app()->bound(ModularSettingsService::class)) {
                    app(ModularSettingsService::class)->get(PinterestSettings::group());
                    $fresh = new PinterestSettings();
                    $fresh->refresh();

                    return $fresh->toArray();
                }
            }
        } catch (Throwable) {
            // Fallback an toàn về config/env nếu bảng settings chưa khởi tạo
        }

        return [];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{
     *   access_token: string,
     *   refresh_token: ?string,
     *   expires_in: ?int,
     *   refresh_token_expires_in: ?int,
     *   scopes: list<string>
     * }
     */
    private function parseTokenPayload(array $body): array
    {
        $rawScope = $body['scope'] ?? '';
        $scopes = is_array($rawScope)
            ? array_values(array_filter(array_map('strval', $rawScope)))
            : array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) $rawScope) ?: [])));

        return [
            'access_token'             => trim((string) $body['access_token']),
            'refresh_token'            => isset($body['refresh_token']) && trim((string) $body['refresh_token']) !== ''
                ? trim((string) $body['refresh_token'])
                : null,
            'expires_in'               => is_numeric($body['expires_in'] ?? null) ? (int) $body['expires_in'] : null,
            'refresh_token_expires_in' => is_numeric($body['refresh_token_expires_in'] ?? null)
                ? (int) $body['refresh_token_expires_in']
                : null,
            'scopes'                   => $scopes,
        ];
    }

    /** CHỨC NĂNG: Lấy chuỗi đã bỏ khoảng trắng, rỗng thì trả null. */
    private function pickString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /** CHỨC NĂNG: Trả địa chỉ gốc của Pinterest API. */
    private function apiBaseUrl(): string
    {
        return rtrim((string) config('visualstyle.pinterest.api_base_url', 'https://api.pinterest.com/v5'), '/');
    }

    /** CHỨC NĂNG: Trả thời gian chờ tối đa (giây) khi gọi Pinterest. */
    private function timeout(): int
    {
        return max(5, (int) config('visualstyle.pinterest.timeout', 20));
    }

    /** CHỨC NĂNG: Ký mã dùng một lần để chống giả mạo callback. */
    private function signNonce(string $nonce): string
    {
        return hash_hmac('sha256', $nonce, (string) config('app.key', 'visual-pinterest-oauth'));
    }

    /** CHỨC NĂNG: Chỉ cho phép đường dẫn nội bộ, tránh chuyển hướng ra ngoài. */
    private function sanitizeRelativeReturnPath(?string $path): string
    {
        $default = (string) config('visualstyle.pinterest.frontend_return_url', '/admin/visual-style/ingredients?tab=pinterest');
        $candidate = trim((string) ($path ?? ''));
        if ($candidate === '' || ! str_starts_with($candidate, '/') || str_starts_with($candidate, '//')) {
            return $default;
        }

        return $candidate;
    }
}
