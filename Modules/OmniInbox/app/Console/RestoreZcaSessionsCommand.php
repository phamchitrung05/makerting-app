<?php

namespace Modules\OmniInbox\Console;

use Illuminate\Console\Command;
use Modules\OmniInbox\Contracts\QrSessionCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\InboxPlatform;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Artisan command khôi phục hàng loạt phiên Zalo Cá nhân
 * (`zalo_personal`) đang hoạt động sang dịch vụ `zca-bridge`.
 * =====================================================================
 *
 * Dùng ngay sau khi khởi động lại server/VPS hoặc restart PM2 `zca-bridge`
 * để tự động nạp lại `{ cookie, imei, user_agent }` từ `CredentialVault`
 * và bật lại WebSocket listener cho các kênh đang `active`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(InboxDriverManager $drivers, ChannelTokenService $tokens): duyệt kênh & gọi `restoreSession()`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tùy chọn `--channel=` (lọc 1 mã kênh cụ thể, không bắt buộc).
 * - OUTPUT: Exit code `Command::SUCCESS` (hoặc `FAILURE` nếu có kênh khôi phục lỗi).
 * =====================================================================
 */
class RestoreZcaSessionsCommand extends Command
{
    protected $signature = 'omni-inbox:zca-restore-sessions {--channel= : Chỉ khôi phục một mã kênh cụ thể}';

    protected $description = 'Khôi phục các phiên Zalo Cá nhân (zalo_personal) đang active từ CredentialVault sang zca-bridge';

    /**
     * CHỨC NĂNG: Duyệt các kênh Zalo Cá nhân đang bật và gửi credentials sang `zca-bridge` để nối lại listener.
     * INPUT: InboxDriverManager $drivers, ChannelTokenService $tokens.
     * OUTPUT: int exit code.
     */
    public function handle(InboxDriverManager $drivers, ChannelTokenService $tokens): int
    {
        $platform = InboxPlatform::ZaloPersonal->value;
        if (! $drivers->supports($platform)) {
            $this->error('Driver [zalo_personal] chưa được đăng ký trong InboxDriverManager.');

            return self::FAILURE;
        }

        $driver = $drivers->driver($platform);
        if (! $driver instanceof QrSessionCapableDriverContract) {
            $this->error('Driver [zalo_personal] không implement QrSessionCapableDriverContract.');

            return self::FAILURE;
        }

        $query = InboxChannel::query()
            ->where('platform', $platform);

        $onlyChannelCode = trim((string) ($this->option('channel') ?? ''));
        if ($onlyChannelCode !== '') {
            $query->where('code', $onlyChannelCode);
        } else {
            $query->where('status', ChannelStatus::Active->value);
        }

        $channels = $query->orderBy('id')->get();
        if ($channels->isEmpty()) {
            $this->info('Không có kênh Zalo Cá nhân nào cần khôi phục phiên.');

            return self::SUCCESS;
        }

        $restored = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($channels as $channel) {
            $creds = $tokens->readCredentials($channel);
            if (empty($creds['cookie']) || empty($creds['imei']) || empty($creds['user_agent'])) {
                $skipped++;
                $this->warn("Bỏ qua [{$channel->code}] ({$channel->name}): thiếu credentials QR đã lưu.");
                continue;
            }

            try {
                $res = $driver->restoreSession($channel);
                $restored++;
                $uid = (string) ($res['own_uid'] ?? $channel->external_channel_id ?? '?');
                $this->info("Đã khôi phục [{$channel->code}] ({$channel->name}) -> UID: {$uid}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("Khôi phục thất bại [{$channel->code}]: {$e->getMessage()}");
            }
        }

        $this->line("Tổng kết: {$restored} khôi phục, {$skipped} bỏ qua, {$failed} lỗi.");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
