<?php

namespace Modules\Order\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticePreparer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job soạn sẵn nội dung & ảnh cho tin thông báo đơn hàng (`PrepareOrderCustomerNoticeJob`).
 * =====================================================================
 *
 * Thực thi bất đồng bộ trên queue cấu hình (`default`) với khóa duy nhất theo
 * `noticeId` (`ShouldBeUnique`, `uniqueFor = 300`) để tránh hai worker cùng dựng ảnh
 * trùng lặp cho một tin thông báo.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): gán `noticeId` và định tuyến queue từ config `order.customer_notices.queue`.
 * - uniqueId(): khóa duy nhất theo ID tin thông báo.
 * - handle(): ủy quyền cho `OrderCustomerNoticePreparer::prepare()`.
 * =====================================================================
 */
class PrepareOrderCustomerNoticeJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Số lần thử tối đa của job. */
    public int $tries = 2;

    /** Thời gian tối đa (giây) cho một lần chạy (bao gồm thời gian chụp ảnh đơn). */
    public int $timeout = 120;

    /** Thời gian giữ khóa chống trùng job (giây). */
    public int $uniqueFor = 300;

    /**
     * CHỨC NĂNG: Khởi tạo job chuẩn bị tin thông báo theo ID và gán queue từ config.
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
     * CHỨC NĂNG: Gọi `OrderCustomerNoticePreparer` để soạn sẵn nội dung tin thông báo.
     * INPUT: OrderCustomerNoticePreparer $preparer. OUTPUT: void.
     * SIDE EFFECT: Cập nhật bản ghi `order_customer_notices` và phát thông báo hội thoại.
     */
    public function handle(OrderCustomerNoticePreparer $preparer): void
    {
        $preparer->prepare($this->noticeId);
    }
}
