<?php

namespace Modules\OmniInbox\Jobs;

use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Drivers\ZaloPersonal\ZaloPersonalBridgeClient;
use Modules\OmniInbox\Enums\ChannelAuthType;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job chạy định kỳ kiểm tra & tự động khôi phục phiên
 * Zalo Cá nhân (`zalo_personal`) khi `zca-bridge` mất trạng thái trong RAM.
 * =====================================================================
 *
 * Khi dịch vụ `zca-bridge` bị restart (ví dụ `apt-daily-upgrade`, reboot VPS,
 * restart supervisor/PM2) hoặc đứt WebSocket tạm thời trong lúc cookie vẫn còn
 * hiệu lực trên máy chủ Zalo, job này tự nạp lại `{ cookie, imei, user_agent }`
 * từ `CredentialVault` sang Bridge mà không cần admin quét lại QR.
 *
 * Cơ chế bảo vệ an toàn:
 * - Bỏ qua nếu `zca-bridge` đang ngoại tuyến/khởi động (`health()` lỗi) để không đốt lượt retry.
 * - Tôn trọng ngắt kết nối thủ công (`zca_manual_disconnect = true`) và phiên QR đang quét.
 * - Giới hạn tối đa `MAX_ATTEMPTS = 3` lần thử kèm giãn cách (0 phút -> 2 phút -> 5 phút)
 *   khi cookie đã bị Zalo thu hồi thật sự để tránh spam request đăng nhập.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(InboxDriverManager $drivers, ChannelTokenService $tokens, ZaloPersonalBridgeClient $bridge):
 *   đối chiếu `/health` với DB và tự khôi phục các kênh đủ điều kiện dưới khóa `Cache::lock()`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các bản ghi `InboxChannel` nền tảng `zalo_personal` có trạng thái `active` hoặc `disconnected`.
 * - OUTPUT: Nối lại phiên `zca-bridge` + đặt `status = active`, hoặc ghi nhận số lần lỗi/dừng retry.
 * =====================================================================
 */
class EnsureZcaSessionsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const MAX_ATTEMPTS = 3;

    public int $tries = 1;

    public int $timeout = 60;

    /**
     * Khoảng chờ tối thiểu (phút) trước khi thử lại ở lần thứ 2 và thứ 3.
     *
     * @var array<int, int>
     */
    private const RETRY_COOLDOWN_MINUTES = [
        1 => 2,
        2 => 5,
    ];

    /**
     * CHỨC NĂNG: Quét các kênh Zalo Cá nhân đã lưu QR và tự khôi phục nếu Bridge mất phiên trong RAM.
     * INPUT: InboxDriverManager $drivers, ChannelTokenService $tokens, ZaloPersonalBridgeClient $bridge.
     * OUTPUT: void.
     */
    public function handle(
        InboxDriverManager $drivers,
        ChannelTokenService $tokens,
        ZaloPersonalBridgeClient $bridge,
    ): void {
        $platform = InboxPlatform::ZaloPersonal->value;
        if (! $drivers->supports($platform)) {
            return;
        }

        $driver = $drivers->driver($platform);
        if (! $driver instanceof QrSessionCapableDriverContract) {
            return;
        }

        $channels = InboxChannel::query()
            ->where('platform', $platform)
            ->whereIn('status', [ChannelStatus::Active->value, ChannelStatus::Disconnected->value])
            ->orderBy('id')
            ->get();

        if ($channels->isEmpty()) {
            return;
        }

        try {
            $health = $bridge->health();
        } catch (Throwable $e) {
            Log::warning('OmniInbox zca-bridge unreachable during EnsureZcaSessionsJob', [
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $bridgeStates = [];
        foreach ((array) ($health['sessions'] ?? []) as $session) {
            if (! is_array($session) || empty($session['channel_code'])) {
                continue;
            }
            $bridgeStates[(string) $session['channel_code']] = (string) ($session['state'] ?? 'disconnected');
        }

        foreach ($channels as $channel) {
            if (($channel->auth_type ?: ChannelAuthType::QrSession->value) !== ChannelAuthType::QrSession->value) {
                continue;
            }

            $settings = is_array($channel->settings_json) ? $channel->settings_json : [];
            if (! empty($settings['zca_manual_disconnect'])) {
                continue;
            }

            $creds = $tokens->readCredentials($channel);
            if (empty($creds['cookie']) || empty($creds['imei']) || empty($creds['user_agent'])) {
                continue;
            }

            $bridgeState = $bridgeStates[(string) $channel->code] ?? 'disconnected';

            if ($bridgeState === 'connected') {
                $this->syncHealthyChannel($channel, $settings);
                continue;
            }

            // Không ngắt ngang phiên QR mà admin đang mở/quét hoặc quá trình restore đang chạy.
            if (in_array($bridgeState, ['qr_starting', 'qr_pending', 'qr_scanned', 'restoring'], true)) {
                continue;
            }

            if (! empty($settings['zca_auto_restore_stopped'])) {
                continue;
            }

            $attempts = (int) ($settings['zca_auto_restore_attempts'] ?? 0);
            if (! $this->shouldAttemptNow($attempts, $settings['zca_auto_restore_last_attempt_at'] ?? null)) {
                continue;
            }

            $this->attemptRestore($channel, $driver, $attempts);
        }
    }

    /**
     * CHỨC NĂNG: Đồng bộ trạng thái `active` và xóa bộ đếm lỗi nếu Bridge đang `connected` khỏe mạnh.
     * INPUT: InboxChannel $channel, array<string, mixed> $settings. OUTPUT: void.
     */
    private function syncHealthyChannel(InboxChannel $channel, array $settings): void
    {
        $needsReset = $channel->status !== ChannelStatus::Active->value
            || ! empty($settings['zca_auto_restore_attempts'])
            || ! empty($settings['zca_auto_restore_stopped'])
            || ! empty($settings['zca_auto_restore_last_error']);

        if (! $needsReset) {
            return;
        }

        unset(
            $settings['zca_auto_restore_attempts'],
            $settings['zca_auto_restore_stopped'],
            $settings['zca_auto_restore_last_attempt_at'],
            $settings['zca_auto_restore_last_error'],
        );

        $channel->forceFill([
            'status'        => ChannelStatus::Active->value,
            'settings_json' => $settings,
        ])->save();
    }

    /**
     * CHỨC NĂNG: Kiểm tra xem đã qua thời gian cooldown giữa các lần tự khôi phục hay chưa.
     * INPUT: int $attempts, mixed $lastAttemptAt. OUTPUT: bool.
     */
    private function shouldAttemptNow(int $attempts, mixed $lastAttemptAt): bool
    {
        if ($attempts <= 0) {
            return true;
        }

        if ($attempts >= self::MAX_ATTEMPTS) {
            return false;
        }

        $cooldownMinutes = self::RETRY_COOLDOWN_MINUTES[$attempts] ?? 5;
        if (! is_string($lastAttemptAt) || trim($lastAttemptAt) === '') {
            return true;
        }

        try {
            $last = CarbonImmutable::parse($lastAttemptAt);

            return CarbonImmutable::now()->gte($last->addMinutes($cooldownMinutes));
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * CHỨC NĂNG: Thực thi `restoreSession()` dưới `Cache::lock` và ghi nhận kết quả / bộ đếm retry.
     * INPUT: InboxChannel $channel, QrSessionCapableDriverContract $driver, int $previousAttempts. OUTPUT: void.
     */
    private function attemptRestore(
        InboxChannel $channel,
        QrSessionCapableDriverContract $driver,
        int $previousAttempts,
    ): void {
        $lock = Cache::lock("omni_inbox:zca_restore:{$channel->id}", 30);
        if (! $lock->get()) {
            return;
        }

        try {
            $fresh = $channel->fresh();
            if ($fresh === null) {
                return;
            }

            $res = $driver->restoreSession($fresh);
            if (($res['state'] ?? '') === 'connected') {
                Log::info('OmniInbox auto-restored Zalo Personal session', [
                    'channel_id'   => $fresh->id,
                    'channel_code' => $fresh->code,
                    'own_uid'      => $res['own_uid'] ?? $fresh->external_channel_id,
                ]);
            }
        } catch (Throwable $e) {
            $fresh = $channel->fresh();
            if ($fresh === null) {
                return;
            }

            $nextAttempts = $previousAttempts + 1;
            $exhausted = $nextAttempts >= self::MAX_ATTEMPTS;

            $settings = is_array($fresh->settings_json) ? $fresh->settings_json : [];
            $settings['zca_auto_restore_attempts'] = $nextAttempts;
            $settings['zca_auto_restore_last_attempt_at'] = CarbonImmutable::now()->toIso8601String();
            $settings['zca_auto_restore_last_error'] = $e->getMessage();
            $settings['zca_auto_restore_stopped'] = $exhausted;

            $fresh->forceFill([
                'status'        => ChannelStatus::Disconnected->value,
                'settings_json' => $settings,
            ])->save();

            Log::warning('OmniInbox auto-restore Zalo Personal failed', [
                'channel_id'   => $fresh->id,
                'channel_code' => $fresh->code,
                'attempt'      => $nextAttempts,
                'stopped'      => $exhausted,
                'error'        => $e->getMessage(),
            ]);
        } finally {
            $lock->release();
        }
    }
}
