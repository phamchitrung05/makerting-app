<?php

namespace Modules\Media\Services\GoogleDrive;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xác thực Google OAuth 2.0 & Service Account JWT cho Drive.
 * =====================================================================
 * Tách riêng toàn bộ luồng ký JWT RS256 và đổi refresh token để lấy
 * Access Token gọi Google Drive API v3.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - getAccessToken()                 : Điểm vào điều phối theo auth_mode (oauth2 | service_account).
 * - fetchServiceAccountAccessToken() : Ký JWT từ Service Account JSON và đổi access_token.
 * - fetchOAuth2AccessToken()         : Đổi OAuth 2.0 refresh_token sang access_token.
 * - base64UrlEncode()                : Mã hóa Base64URL chuẩn RFC 7515 cho JWT.
 * =====================================================================
 */
class GoogleDriveAuthService
{
    private const TOKEN_ENDPOINT = 'https://oauth2.googleapis.com/token';
    private const DRIVE_SCOPE = 'https://www.googleapis.com/auth/drive';

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy Access Token Google Drive theo cấu hình auth_mode hiện hành.
     * =====================================================================
     * INPUT: array<string, mixed> $config (cấu hình đã hợp nhất từ MediaStorageSettings).
     * OUTPUT: array{ok: bool, access_token?: string, service_email?: string, message?: string}.
     * SIDE EFFECT: Gọi HTTP POST tới Google OAuth token endpoint.
     * =====================================================================
     */
    public function getAccessToken(array $config): array
    {
        $authMode = (string) ($config['google_drive_auth_mode'] ?? 'service_account');

        try {
            return $authMode === 'oauth2'
                ? $this->fetchOAuth2AccessToken($config)
                : $this->fetchServiceAccountAccessToken($config);
        } catch (Throwable $e) {
            return [
                'ok'      => false,
                'message' => 'Xác thực Google Drive thất bại: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ký JWT bằng private_key trong Service Account JSON và đổi access_token.
     * =====================================================================
     * INPUT: array<string, mixed> $config (google_drive_service_account_json).
     * OUTPUT: array{ok: bool, access_token?: string, service_email?: string, message?: string}.
     * =====================================================================
     */
    protected function fetchServiceAccountAccessToken(array $config): array
    {
        $rawJson = trim((string) ($config['google_drive_service_account_json'] ?? ''));
        if ($rawJson === '') {
            return [
                'ok'      => false,
                'message' => 'Chưa cấu hình Service Account JSON.',
            ];
        }

        $creds = json_decode($rawJson, true);
        if (! is_array($creds) || empty($creds['client_email']) || empty($creds['private_key'])) {
            return [
                'ok'      => false,
                'message' => 'Service Account JSON không hợp lệ (thiếu client_email hoặc private_key).',
            ];
        }

        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']) ?: '');
        $claim = $this->base64UrlEncode(json_encode([
            'iss'   => (string) $creds['client_email'],
            'scope' => self::DRIVE_SCOPE,
            'aud'   => self::TOKEN_ENDPOINT,
            'exp'   => $now + 3600,
            'iat'   => $now,
        ]) ?: '');

        $unsigned = "{$header}.{$claim}";
        $signature = '';
        if (! @openssl_sign($unsigned, $signature, (string) $creds['private_key'], OPENSSL_ALGO_SHA256)) {
            return [
                'ok'      => false,
                'message' => 'Không ký được JWT từ private_key trong Service Account JSON.',
            ];
        }

        $jwt = $unsigned . '.' . $this->base64UrlEncode($signature);

        $res = Http::asForm()->timeout(15)->post(self::TOKEN_ENDPOINT, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion'  => $jwt,
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            $err = $res->json('error_description') ?? $res->json('error') ?? ('HTTP ' . $res->status());

            return [
                'ok'      => false,
                'message' => "Google OAuth từ chối Service Account: {$err}",
            ];
        }

        return [
            'ok'            => true,
            'access_token'  => (string) $res->json('access_token'),
            'service_email' => (string) $creds['client_email'],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đổi refresh_token OAuth 2.0 sang access_token tạm thời.
     * =====================================================================
     * INPUT: array<string, mixed> $config (client_id, client_secret, refresh_token).
     * OUTPUT: array{ok: bool, access_token?: string, message?: string}.
     * =====================================================================
     */
    protected function fetchOAuth2AccessToken(array $config): array
    {
        $clientId = trim((string) ($config['google_drive_client_id'] ?? ''));
        $clientSecret = trim((string) ($config['google_drive_client_secret'] ?? ''));
        $refreshToken = trim((string) ($config['google_drive_refresh_token'] ?? ''));

        if ($clientId === '' || $clientSecret === '' || $refreshToken === '') {
            return [
                'ok'      => false,
                'message' => 'Thiếu Client ID, Client Secret hoặc Refresh Token để xác thực OAuth 2.0.',
            ];
        }

        $res = Http::asForm()->timeout(15)->post(self::TOKEN_ENDPOINT, [
            'client_id'     => $clientId,
            'client_secret' => $clientSecret,
            'refresh_token' => $refreshToken,
            'grant_type'    => 'refresh_token',
        ]);

        if (! $res->successful() || ! $res->json('access_token')) {
            $err = $res->json('error_description') ?? $res->json('error') ?? ('HTTP ' . $res->status());

            return [
                'ok'      => false,
                'message' => "Không đổi được Access Token Google Drive: {$err}",
            ];
        }

        return [
            'ok'           => true,
            'access_token' => (string) $res->json('access_token'),
        ];
    }

    /**
     * CHỨC NĂNG: Mã hóa chuỗi sang Base64URL không padding cho JWT header/claim/signature.
     * INPUT: string $data. OUTPUT: string.
     */
    protected function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
