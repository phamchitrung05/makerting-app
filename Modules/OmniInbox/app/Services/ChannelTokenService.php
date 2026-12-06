<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Models\InboxChannel;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý mã hóa/giải mã thông tin xác thực kênh chat và
 * làm mới Access Token an toàn bằng `Cache::lock()` chống race condition.
 * =====================================================================
 */
class ChannelTokenService
{
    public function __construct(
        protected readonly CredentialVault $vault,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function readCredentials(InboxChannel $channel): array
    {
        $plain = $this->vault->decryptOrNull($channel->credentials_encrypted);
        if ($plain === null || trim($plain) === '') {
            return [];
        }

        $decoded = json_decode($plain, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    public function writeCredentials(InboxChannel $channel, array $credentials, bool $merge = true): InboxChannel
    {
        $payload = $merge
            ? array_merge($this->readCredentials($channel), $credentials)
            : $credentials;

        // Loại bỏ key rỗng null nếu không cần lưu đè trắng.
        $filtered = array_filter($payload, static fn ($v): bool => $v !== null && $v !== '');

        $channel->forceFill([
            'credentials_encrypted' => $filtered !== []
                ? $this->vault->encrypt((string) json_encode($filtered, JSON_UNESCAPED_UNICODE))
                : null,
        ])->save();

        return $channel;
    }

    public function getCredential(InboxChannel $channel, string $key, ?string $default = null): ?string
    {
        $creds = $this->readCredentials($channel);
        $val = $creds[$key] ?? null;

        if (! is_string($val) || trim($val) === '') {
            return $default;
        }

        return $val;
    }

    /**
     * Trả bản tóm tắt che giấu bí mật để hiển thị an toàn lên UI Admin.
     *
     * @return array<string, mixed>
     */
    public function maskedCredentials(InboxChannel $channel): array
    {
        $creds = $this->readCredentials($channel);
        $out = [];

        foreach ($creds as $key => $value) {
            if (! is_string($value) || $value === '') {
                continue;
            }
            $out[$key] = $this->maskSecret($value);
        }

        return $out;
    }

    /**
     * Đảm bảo trả Access Token còn hiệu lực (tự refresh có khóa lock nếu sắp hết hạn).
     */
    public function ensureValidAccessToken(InboxChannel $channel): ?string
    {
        $currentToken = $this->getCredential($channel, 'access_token')
            ?? $this->getCredential($channel, 'page_access_token');

        if ($channel->token_expires_at === null || $channel->token_expires_at->isFuture() && $channel->token_expires_at->diffInMinutes(now()) > 120) {
            return $currentToken;
        }

        $driver = app(InboxDriverManager::class)->forChannel($channel);
        if (! $driver instanceof OAuthCapableDriverContract) {
            return $currentToken;
        }

        return Cache::lock("omni-inbox:token-refresh:{$channel->id}", 30)->block(10, function () use ($channel, $driver, $currentToken): ?string {
            /** @var InboxChannel $fresh */
            $fresh = InboxChannel::query()->findOrFail($channel->id);
            $freshToken = $this->getCredential($fresh, 'access_token')
                ?? $this->getCredential($fresh, 'page_access_token');

            if ($fresh->token_expires_at === null || ($fresh->token_expires_at->isFuture() && $fresh->token_expires_at->diffInMinutes(now()) > 120)) {
                return $freshToken;
            }

            $refreshToken = $this->getCredential($fresh, 'refresh_token');
            if ($refreshToken === null) {
                return $freshToken ?? $currentToken;
            }

            try {
                $dto = $driver->refreshToken($fresh, $refreshToken);
                $this->writeCredentials($fresh, array_merge([
                    'access_token'  => $dto->accessToken,
                    'refresh_token' => $dto->refreshToken ?? $refreshToken,
                ], $dto->extraCredentials));

                $fresh->forceFill([
                    'token_expires_at'         => $dto->accessTokenExpiresAt,
                    'refresh_token_expires_at' => $dto->refreshTokenExpiresAt ?? $fresh->refresh_token_expires_at,
                    'status'                   => ChannelStatus::Active->value,
                ])->save();

                return $dto->accessToken;
            } catch (\Throwable $e) {
                $fresh->forceFill(['status' => ChannelStatus::TokenExpired->value])->save();
                throw $e;
            }
        });
    }

    private function maskSecret(string $secret): string
    {
        $len = mb_strlen($secret, 'UTF-8');
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return mb_substr($secret, 0, 4, 'UTF-8') . str_repeat('*', max(4, $len - 8)) . mb_substr($secret, -4, null, 'UTF-8');
    }
}
