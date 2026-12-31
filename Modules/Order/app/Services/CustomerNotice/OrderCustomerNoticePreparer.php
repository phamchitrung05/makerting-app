<?php

namespace Modules\Order\Services\CustomerNotice;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Enums\OrderNoticeMode;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service soạn nội dung cho tin báo khách đã đến giờ (`OrderCustomerNoticePreparer`).
 * =====================================================================
 *
 * Đọc lại đơn tại thời điểm soạn, tạo nội dung và ảnh đơn, rồi chuyển tin sang
 * `awaiting_approval` (kèm `auto_send_at` nếu loại tin đang ở chế độ `auto`,
 * hoặc để `null` chờ shop bấm gửi ở chế độ `manual`). Không tự gọi gửi tin trực tiếp.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - prepare(): soạn một tin `scheduled` đã đến giờ và tính mốc `auto_send_at` khi bật tự gửi.
 * - saveIfStillScheduled(): khóa dòng và chỉ ghi khi tin vẫn còn chờ soạn.
 * - notifyChanged(): báo màn hình chat tải lại thẻ tin.
 * =====================================================================
 */
class OrderCustomerNoticePreparer
{
    /**
     * CHỨC NĂNG: Khởi tạo service với composer tạo nội dung tin và bộ đọc cài đặt tin báo đơn hàng.
     * INPUT: OrderCustomerNoticeComposer $composer, OrderNoticeConfig $config. OUTPUT: instance.
     */
    public function __construct(
        private readonly OrderCustomerNoticeComposer $composer,
        private readonly OrderNoticeConfig $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Soạn nội dung cho một tin đang chờ soạn và đã đến giờ.
     * =====================================================================
     * INPUT : int $noticeId.
     * OUTPUT: void. Tin không tồn tại, chưa đến giờ hoặc không còn `scheduled` thì bỏ qua.
     * SIDE EFFECT: Có thể tạo ảnh đơn trong Media; cập nhật tin (kèm `auto_send_at` nếu `auto`); báo realtime.
     * TRANSACTION: Tạo ảnh mất vài giây nên làm NGOÀI transaction; chỉ khóa dòng khi ghi kết quả.
     * =====================================================================
     */
    public function prepare(int $noticeId): void
    {
        $notice = OrderCustomerNotice::query()->find($noticeId);
        $type = $notice?->typeEnum();

        if (
            $notice === null
            || $type === null
            || $notice->status !== OrderNoticeStatus::Scheduled->value
            || $notice->scheduled_at?->isFuture()
        ) {
            return;
        }

        $order = Order::withTrashed()->find($notice->order_id);
        $skipReason = $order === null ? 'order_cancelled' : $this->composer->skipReason($order, $type);

        if ($skipReason !== null) {
            $changes = [
                'status'       => OrderNoticeStatus::Skipped->value,
                'skip_reason'  => $skipReason,
                'auto_send_at' => null,
                'hold_reason'  => null,
            ];
        } else {
            // Khóa nội dung lấy từ cùng bản đọc đơn với nội dung, để lúc gửi phát hiện được đơn đã đổi.
            $contentKey = $this->composer->contentKey($order, $type);
            $composed = $this->composer->compose($order, $type);
            $preparedAt = now();
            $autoSendAt = $this->config->mode($type) === OrderNoticeMode::Auto
                ? $this->config->nextAllowedSendAt($preparedAt->copy())->utc()
                : null;

            $changes = [
                'status'           => OrderNoticeStatus::AwaitingApproval->value,
                'conversation_id'  => (int) $order->conversation_id,
                'content'          => $composed['content'],
                'attachments_json' => $composed['attachments'],
                'content_key'      => $contentKey,
                'prepared_at'      => $preparedAt,
                'auto_send_at'     => $autoSendAt,
                'hold_reason'      => null,
            ];
        }

        $previousConversationId = (int) $notice->conversation_id;
        if (! $this->saveIfStillScheduled($noticeId, $changes)) {
            return;
        }

        $conversationId = (int) ($changes['conversation_id'] ?? $previousConversationId);
        foreach (array_unique([$previousConversationId, $conversationId]) as $id) {
            $this->notifyChanged($id);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Ghi kết quả soạn nếu tin vẫn còn `scheduled`.
     * =====================================================================
     * INPUT : int $noticeId, array $changes.
     * OUTPUT: bool (false khi shop đã hủy hoặc tin đã bị thay trong lúc tạo ảnh).
     * SIDE EFFECT: Khóa và cập nhật một dòng `order_customer_notices` trong transaction.
     * =====================================================================
     */
    private function saveIfStillScheduled(int $noticeId, array $changes): bool
    {
        return DB::transaction(static function () use ($noticeId, $changes): bool {
            $locked = OrderCustomerNotice::query()->whereKey($noticeId)->lockForUpdate()->first();

            if ($locked === null || $locked->status !== OrderNoticeStatus::Scheduled->value) {
                return false;
            }

            $locked->fill($changes)->save();

            return true;
        });
    }

    /**
     * CHỨC NĂNG: Báo màn hình chat tải lại thẻ tin; lỗi realtime không làm hỏng việc soạn.
     * INPUT: int $conversationId. OUTPUT: void. SIDE EFFECT: phát event qua contract; ghi log khi lỗi.
     */
    private function notifyChanged(int $conversationId): void
    {
        if ($conversationId <= 0 || ! app()->bound(ConversationMessengerContract::class)) {
            return;
        }

        try {
            app(ConversationMessengerContract::class)->notifyChanged($conversationId, 'order_notice_changed');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
