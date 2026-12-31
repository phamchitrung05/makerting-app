<?php

namespace Modules\Order\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeAutoSender;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job tự gửi tin thông báo đơn hàng đã đến hạn (`AutoSendOrderCustomerNoticeJob`).
 * =====================================================================
 *
 * Thực thi bất đồng bộ trên queue cấu hình (`default`) với khóa duy nhất theo
 * `noticeId` (`ShouldBeUnique`, `uniqueFor = 120`) để tránh hai worker cùng gọi
 * gửi trùng một tin thông báo.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): gán `noticeId` và định tuyến queue từ config `order.customer_notices.queue`.
 * - uniqueId(): khóa duy nhất theo ID tin thông báo.
 * - handle(): ủy quyền cho `OrderCustomerNoticeAutoSender::sendAutomatically()`.
 * - failed(): dừng tự gửi, để tin chờ shop khi job lỗi bất ngờ.
 * =====================================================================
 */
class AutoSendOrderCustomerNoticeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Số lần thử tối đa của job. */
    public int $tries = 1;

    /** Thời gian tối đa (giây) cho một lần chạy. */
    public int $timeout = 60;

    /** Thời gian giữ khóa chống trùng job (giây). */
    public int $uniqueFor = 120;

    /**
     * CHỨC NĂNG: Khởi tạo job tự gửi tin thông báo theo ID và gán queue từ config.
     * INPUT: int $noticeId.
     */
    public function __construct(
        public readonly int $noticeId,
    ) {
        $this->onQueue((string) config('order.customer_notices.queue', 'default'));
    }

    /**
     * CHỨC NĂNG: Trả định danh duy nhất của job theo `noticeId`.
     * INPUT: không. OUTPUT: string.
     */
    public function uniqueId(): string
    {
        return (string) $this->noticeId;
    }

    /**
     * CHỨC NĂNG: Gọi `OrderCustomerNoticeAutoSender::sendAutomatically()` để tự gửi tin thông báo.
     * INPUT: OrderCustomerNoticeAutoSender $autoSender. OUTPUT: void.
     * SIDE EFFECT: Gửi tin qua kênh hội thoại, cập nhật `order_customer_notices` và phát thông báo realtime.
     */
    public function handle(OrderCustomerNoticeAutoSender $autoSender): void
    {
        $autoSender->sendAutomatically($this->noticeId);
    }

    /**
     * CHỨC NĂNG: Job lỗi bất ngờ thì để tin chờ shop bấm gửi, không để lịch mỗi phút thử lại mãi.
     * INPUT: ?Throwable $exception. OUTPUT: void. SIDE EFFECT: ghi `hold_reason` cho tin.
     */
    public function failed(?Throwable $exception): void
    {
        app(OrderCustomerNoticeAutoSender::class)->holdAfterFailure($this->noticeId);
    }
}
