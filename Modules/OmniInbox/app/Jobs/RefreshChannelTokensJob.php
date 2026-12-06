<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\OmniInbox\Contracts\OAuthCapableDriverContract;
use Modules\OmniInbox\Drivers\InboxDriverManager;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Models\InboxChannel;
use Modules\OmniInbox\Services\ChannelTokenService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job chạy định kỳ làm mới chủ động OAuth Access Token
 * sắp hết hạn cho các kênh OmniInbox (như Zalo OA 25h).
 * =====================================================================
 *
 * Được đăng ký chạy mỗi giờ qua Laravel Scheduler để bảo đảm token Zalo OA
 * không bị gián đoạn trước thời điểm hết hạn 3 giờ, đồng thời xoay vòng
 * Refresh Token single-use an toàn thông qua `ChannelTokenService::refreshAccessToken()`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(InboxDriverManager $drivers, ChannelTokenService $tokens): quét các kênh
 *   có `token_expires_at` sắp hết hạn trong vòng 180 phút và làm mới an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bản ghi `InboxChannel` ở trạng thái `active` hoặc `token_expired`.
 * - OUTPUT: Token mới mã hóa trong DB hoặc ghi nhận log cảnh báo khi refresh thất bại.
 * =====================================================================
 */
class RefreshChannelTokensJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * =====================================================================
     * CHỨC NĂNG: Quét các kênh OAuth sắp/đã hết hạn token trong vòng 3 giờ tới
     * và gọi `ChannelTokenService::refreshAccessToken()` theo từng kênh.
     * =====================================================================
     *
     * INPUT:
     * - $drivers: InboxDriverManager để lọc các driver có `OAuthCapableDriverContract`.
     * - $tokens: ChannelTokenService thực hiện refresh dưới khóa `Cache::lock()`.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Gia hạn token + `token_expires_at` cho các kênh hợp lệ; giữ nguyên vòng lặp
     *   khi 1 kênh bị lỗi (`ChannelTokenService` đã đánh dấu `token_expired`).
     * =====================================================================
     */
    public function handle(InboxDriverManager $drivers, ChannelTokenService $tokens): void
    {
        $threshold = now()->addMinutes(180);

        $channels = InboxChannel::query()
            ->whereIn('status', [ChannelStatus::Active->value, ChannelStatus::TokenExpired->value])
            ->whereNotNull('token_expires_at')
            ->where('token_expires_at', '<=', $threshold)
            ->orderBy('token_expires_at')
            ->get();

        foreach ($channels as $channel) {
            if (! $drivers->supports((string) $channel->platform)) {
                continue;
            }

            $driver = $drivers->forChannel($channel);
            if (! $driver instanceof OAuthCapableDriverContract) {
                continue;
            }

            if ($tokens->getCredential($channel, 'refresh_token') === null) {
                continue;
            }

            try {
                $tokens->refreshAccessToken($channel, false, 180);
            } catch (\Throwable $e) {
                Log::warning('OmniInbox proactive token refresh failed', [
                    'channel_id' => $channel->id,
                    'platform'   => $channel->platform,
                    'error'      => $e->getMessage(),
                ]);
            }
        }
    }
}
