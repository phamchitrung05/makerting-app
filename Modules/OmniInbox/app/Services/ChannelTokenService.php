<?php

namespace Modules\OmniInbox\Services;

use Illuminate\Support\Facades\Cache;
use Modules\Core\Services\CredentialVault;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Models\InboxChannel;
use RuntimeException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quản lý mã hóa/giải mã thông tin xác thực kênh chat và
 * làm mới Access Token an toàn bằng `Cache::lock()` chống race condition.
 * =====================================================================
 *
 * Bảo vệ các bí mật (`page_access_token`, `access_token`, `refresh_token`,
 * `app_id`, `app_secret`, `verify_token`, `oa_secret_key`) qua `CredentialVault`,
 * che giấu token khi trả ra UI (`maskedCredentials`) và chống xung đột refresh
 * token single-use bằng khóa phân tán `Cache::lock()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(CredentialVault $vault): inject bộ mã hóa trung tâm.
 * - readCredentials(InboxChannel $channel): giải mã JSON credentials thành mảng.
 * - writeCredentials(InboxChannel $channel, array $credentials, bool $merge): mã hóa và lưu DB.
 * - getCredential(InboxChannel $channel, string $key, ?string $default): đọc một khóa bí mật.
 * - maskedCredentials(InboxChannel $channel): trả bản tóm tắt che ký tự giữa cho UI Admin.
 * - ensureValidAccessToken(InboxChannel $channel): kiểm tra hạn & tự refresh an toàn trong `Cache::lock()`.
 * - refreshAccessToken(InboxChannel $channel, bool $force): làm mới token chủ động từ job hoặc Admin API.
 * - resolveStoredAccessToken(InboxChannel $channel): đọc access_token hoặc page_access_token đang lưu.
 * - needsProactiveRefresh(InboxChannel $channel, ?string $token, int $leadMinutes): kiểm tra token cần refresh chưa.
 * - maskSecret(string $secret): che giấu chuỗi bí mật chỉ giữ 4 ký tự đầu/cuối.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboxChannel`, mảng `$credentials` thuần hoặc tên khóa `$key`.
 * - OUTPUT: Mảng credentials giải mã / che giấu hoặc Access Token còn hạn.
 * =====================================================================
 */
class ChannelTokenService
{
    /**
     * CHỨC NĂNG: Khởi tạo service quản lý credentials với `CredentialVault`.
     * INPUT: CredentialVault $vault. OUTPUT: instance ChannelTokenService.
     */
    public function __construct(
        protected readonly CredentialVault $vault,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Giải mã cột `credentials_encrypted` của kênh thành mảng key-value.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần đọc thông tin xác thực.
     *
     * OUTPUT:
     * - array<string, mixed>: mảng credentials đã giải mã (rỗng nếu trống hoặc lỗi).
     * =====================================================================
     *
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
     * =====================================================================
     * CHỨC NĂNG: Lọc key rỗng, mã hóa JSON credentials và lưu vào `InboxChannel`.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel đích.
     * - $credentials: array<string, mixed> các khóa cần lưu.
     * - $merge: bool (true = trộn giữ nguyên các khóa cũ không ghi đè; false = thay mới hoàn toàn).
     *
     * OUTPUT:
     * - InboxChannel: chính instance kênh sau khi đã save.
     *
     * SIDE EFFECT:
     * - UPDATE cột `credentials_encrypted` trong bảng `inbox_channels`.
     * =====================================================================
     *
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

    /**
     * CHỨC NĂNG: Lấy giá trị chuỗi của một key xác thực cụ thể trên kênh.
     * INPUT: InboxChannel $channel, string $key, ?string $default.
     * OUTPUT: ?string (trả `$default` nếu thiếu hoặc chuỗi trắng).
     */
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
     * =====================================================================
     * CHỨC NĂNG: Tạo bản tóm tắt credentials đã che giấu bí mật để hiển thị UI Admin.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần đọc bản tóm tắt.
     *
     * OUTPUT:
     * - array<string, mixed>: map `key => masked_value` không chứa chuỗi bí mật gốc.
     * =====================================================================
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
     * =====================================================================
     * CHỨC NĂNG: Bảo đảm trả Access Token còn hiệu lực (tự refresh an toàn
     * bằng `Cache::lock()` nếu token sắp hết hạn trong vòng 120 phút).
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần lấy Access Token hợp lệ.
     *
     * OUTPUT:
     * - ?string: Access Token hoặc Page Access Token còn hiệu lực.
     *
     * SIDE EFFECT:
     * - Nếu kênh thuộc `OAuthCapableDriverContract` và token sắp hết hạn: gọi API refresh,
     *   lưu cặp token mới + `token_expires_at` + `status = active` hoặc đánh dấu `token_expired` nếu lỗi.
     *
     * EXCEPTION/TRANSACTION:
     * - Sử dụng `Cache::lock("omni-inbox:token-refresh:{$channel->id}", 30)->block(10)`
     *   để chống race condition giữa các queue worker; rethrow `Throwable` nếu refresh thất bại.
     * =====================================================================
     */
    public function ensureValidAccessToken(InboxChannel $channel): ?string
    {
        $currentToken = $this->resolveStoredAccessToken($channel);

        if (! $this->needsProactiveRefresh($channel, $currentToken, 120)) {
            return $currentToken;
        }

        return $this->refreshAccessToken($channel, false, 120) ?? $currentToken;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Làm mới Access Token thông qua OAuthCapableDriverContract dưới khóa `Cache::lock()`.
     * =====================================================================
     *
     * INPUT:
     * - $channel: InboxChannel cần làm mới token.
     * - $force: bool (true = ép refresh ngay cả khi token chưa hết hạn; false = chỉ refresh khi sắp/đã hết hạn).
     * - $leadMinutes: số phút đệm trước khi hết hạn để kích hoạt refresh (mặc định 180 cho job, 120 lúc gửi tin).
     *
     * OUTPUT:
     * - ?string: Access Token mới sau khi làm mới (hoặc token hiện tại nếu không cần/không hỗ trợ OAuth).
     *
     * SIDE EFFECT:
     * - Cập nhật `credentials_encrypted`, `token_expires_at`, `refresh_token_expires_at` và `status` của kênh.
     * - Nếu gọi API refresh lỗi: đánh dấu `status = token_expired` và rethrow exception.
     *
     * EXCEPTION/TRANSACTION:
     * - Dùng `Cache::lock("omni-inbox:token-refresh:{$channel->id}", 30)->block(10)` bảo vệ Refresh Token dùng 1 lần.
     * =====================================================================
     */
    public function refreshAccessToken(InboxChannel $channel, bool $force = true, int $leadMinutes = 180): ?string
    {
        $driver = app(InboxDriverManager::class)->forChannel($channel);
        if (! $driver instanceof OAuthCapableDriverContract) {
            return $this->resolveStoredAccessToken($channel);
        }

        return Cache::lock("omni-inbox:token-refresh:{$channel->id}", 30)->block(10, function () use ($channel, $driver, $force, $leadMinutes): ?string {
            /** @var InboxChannel $fresh */
            $fresh = InboxChannel::query()->findOrFail($channel->id);
            $freshToken = $this->resolveStoredAccessToken($fresh);

            if (! $force && ! $this->needsProactiveRefresh($fresh, $freshToken, $leadMinutes)) {
                return $freshToken;
            }

            $refreshToken = $this->getCredential($fresh, 'refresh_token');
            if ($refreshToken === null) {
                if ($force) {
                    throw new RuntimeException('Kênh chưa có Refresh Token để làm mới.');
                }

                return $freshToken;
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

    /**
     * CHỨC NĂNG: Đọc Access Token đang lưu theo thứ tự ưu tiên `access_token` -> `page_access_token`.
     * INPUT: InboxChannel $channel. OUTPUT: ?string.
     */
    private function resolveStoredAccessToken(InboxChannel $channel): ?string
    {
        return $this->getCredential($channel, 'access_token')
            ?? $this->getCredential($channel, 'page_access_token');
    }

    /**
     * CHỨC NĂNG: Kiểm tra token đã thiếu hoặc đang nằm trong ngưỡng `$leadMinutes` phút trước khi hết hạn hay chưa.
     * INPUT: InboxChannel $channel, ?string $currentToken, int $leadMinutes. OUTPUT: bool.
     */
    private function needsProactiveRefresh(InboxChannel $channel, ?string $currentToken, int $leadMinutes): bool
    {
        if ($currentToken === null) {
            return $this->getCredential($channel, 'refresh_token') !== null;
        }

        if ($channel->token_expires_at === null) {
            return false;
        }

        if ($channel->token_expires_at->isPast()) {
            return true;
        }

        return $channel->token_expires_at->diffInMinutes(now()) <= $leadMinutes;
    }

    /**
     * CHỨC NĂNG: Che giấu phần giữa của chuỗi bí mật, chỉ giữ tối đa 4 ký tự đầu và cuối.
     * INPUT: string $secret. OUTPUT: string đã che bằng dấu `*`.
     */
    private function maskSecret(string $secret): string
    {
        $len = mb_strlen($secret, 'UTF-8');
        if ($len <= 8) {
            return str_repeat('*', $len);
        }

        return mb_substr($secret, 0, 4, 'UTF-8') . str_repeat('*', max(4, $len - 8)) . mb_substr($secret, -4, null, 'UTF-8');
    }
}
