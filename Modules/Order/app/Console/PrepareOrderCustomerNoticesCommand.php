<?php

namespace Modules\Order\Console;

use Illuminate\Console\Command;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Jobs\AutoSendOrderCustomerNoticeJob;
use Modules\Order\Jobs\PrepareOrderCustomerNoticeJob;
use Modules\Order\Models\OrderCustomerNotice;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Lệnh Artisan quét tin thông báo đơn hàng đến giờ soạn hoặc
 * đến hạn tự gửi để đẩy job tương ứng vào hàng đợi.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - handle(): quét dòng `scheduled` (`scheduled_at <= now()`) để dispatch `PrepareOrderCustomerNoticeJob`
 *             và quét dòng `awaiting_approval` (`auto_send_at <= now()`) để dispatch `AutoSendOrderCustomerNoticeJob`.
 * =====================================================================
 */
class PrepareOrderCustomerNoticesCommand extends Command
{
    protected $signature = 'order:prepare-customer-notices
                            {--limit=50 : Số tin thông báo tối đa đưa vào hàng đợi mỗi lượt quét}';

    protected $description = 'Quét các tin thông báo đơn hàng đến giờ soạn và đến hạn tự gửi để đưa vào hàng đợi xử lý.';

    /**
     * =====================================================================
     * CHỨC NĂNG: Quét tin `scheduled` đến hạn soạn và tin `awaiting_approval` đến hạn tự gửi.
     * =====================================================================
     *
     * INPUT: Tùy chọn `--limit` (mặc định 50, áp dụng cho từng lượt quét).
     * OUTPUT: int (`Command::SUCCESS`).
     * SIDE EFFECT: Dispatch `PrepareOrderCustomerNoticeJob` và `AutoSendOrderCustomerNoticeJob`.
     * =====================================================================
     */
    public function handle(): int
    {
        $limit = max(1, min(500, (int) $this->option('limit')));
        $now = now();

        $prepareIds = OrderCustomerNotice::query()
            ->where('status', OrderNoticeStatus::Scheduled->value)
            ->where('scheduled_at', '<=', $now)
            ->orderBy('scheduled_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($prepareIds as $noticeId) {
            PrepareOrderCustomerNoticeJob::dispatch((int) $noticeId);
        }

        $autoSendIds = OrderCustomerNotice::query()
            ->where('status', OrderNoticeStatus::AwaitingApproval->value)
            ->whereNotNull('auto_send_at')
            ->where('auto_send_at', '<=', $now)
            ->orderBy('auto_send_at')
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($autoSendIds as $noticeId) {
            AutoSendOrderCustomerNoticeJob::dispatch((int) $noticeId);
        }

        $this->info(sprintf(
            'Đã đưa %d tin thông báo vào hàng đợi soạn và %d tin vào hàng đợi tự gửi.',
            $prepareIds->count(),
            $autoSendIds->count(),
        ));

        return self::SUCCESS;
    }
}
