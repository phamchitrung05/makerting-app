<?php

namespace Modules\Order\Services\CustomerNotice;

use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thao tác trên một dòng tin báo khách, dùng chung cho đường
 * shop bấm gửi và đường hệ thống tự gửi (`OrderCustomerNoticeRowGuard`).
 * =====================================================================
 *
 * Mọi nhánh rời khỏi `awaiting_approval` đều xóa `auto_send_at` và `hold_reason`.
 * Các method ghi dữ liệu phải được gọi trong transaction đã khóa dòng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - lock(): khóa dòng tin.
 * - checkOrderAndContent(): đọc lại đơn, bỏ qua hoặc đưa về soạn lại khi cần.
 * - markAsSent(): ghi nhận đã gửi.
 * - attachments(): danh sách tệp đính kèm của tin.
 * - notifyChanged(): báo màn hình chat tải lại thẻ tin.
 * =====================================================================
 */
class OrderCustomerNoticeRowGuard
{
    private const STALE_CONTENT_MESSAGE = 'Số tiền hoặc cách nhận hàng của đơn vừa thay đổi. Tin đang được soạn lại, mình xem lại rồi bấm gửi giúp em.';

    /** CHỨC NĂNG: Tiêm composer để kiểm tra điều kiện và khóa nội dung. INPUT: OrderCustomerNoticeComposer. OUTPUT: instance. */
    public function __construct(
        private readonly OrderCustomerNoticeComposer $composer,
    ) {}

    /** CHỨC NĂNG: Khóa dòng `order_customer_notices` trong transaction. INPUT: int $noticeId, bool $failIfMissing. OUTPUT: ?OrderCustomerNotice. */
    public function lock(int $noticeId, bool $failIfMissing = false): ?OrderCustomerNotice
    {
        $query = OrderCustomerNotice::query()->whereKey($noticeId)->lockForUpdate();

        return $failIfMissing ? $query->firstOrFail() : $query->first();
    }

    /**
     * CHỨC NĂNG: Đọc lại đơn và xử lý chung nhánh `skipReason` (`skipped`) hoặc `contentKey` đổi (`scheduled`).
     * INPUT: OrderCustomerNotice $locked, OrderNoticeType $type.
     *
     * @return array{state: 'ready'|'skipped'|'recompose', order: ?Order, error: ?string}
     */
    public function checkOrderAndContent(OrderCustomerNotice $locked, OrderNoticeType $type): array
    {
        $order = Order::withTrashed()->find($locked->order_id);
        $skipReason = $order === null
            ? 'order_cancelled'
            : $this->composer->skipReason($order, $type);

        if ($skipReason !== null) {
            $locked->status = OrderNoticeStatus::Skipped->value;
            $locked->skip_reason = $skipReason;
            $locked->auto_send_at = null;
            $locked->hold_reason = null;
            $locked->save();

            return [
                'state' => 'skipped',
                'order' => null,
                'error' => OrderCustomerNoticeComposer::skipReasonLabel($skipReason)
                    ?? 'Đơn hàng không còn đủ điều kiện gửi tin thông báo.',
            ];
        }

        $currentKey = $this->composer->contentKey($order, $type);
        if ((string) $locked->content_key !== $currentKey) {
            $locked->status = OrderNoticeStatus::Scheduled->value;
            $locked->scheduled_at = now();
            $locked->auto_send_at = null;
            $locked->hold_reason = null;
            $locked->save();

            return [
                'state' => 'recompose',
                'order' => $order,
                'error' => self::STALE_CONTENT_MESSAGE,
            ];
        }

        return [
            'state' => 'ready',
            'order' => $order,
            'error' => null,
        ];
    }

    /** CHỨC NĂNG: Ghi nhận tin đã gửi thành công và xóa `auto_send_at`, `hold_reason`. */
    public function markAsSent(OrderCustomerNotice $locked, int $conversationId, ?int $sentBy, ?int $messageId): void
    {
        $locked->conversation_id = $conversationId;
        $locked->status = OrderNoticeStatus::Sent->value;
        $locked->sent_at = now();
        $locked->sent_by = $sentBy;
        $locked->message_id = $messageId;
        $locked->auto_send_at = null;
        $locked->hold_reason = null;
        $locked->save();
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng đính kèm của tin thông báo trước khi gọi contract gửi.
     *
     * @return list<array<string, mixed>>
     */
    public function attachments(OrderCustomerNotice $locked): array
    {
        return is_array($locked->attachments_json)
            ? array_values($locked->attachments_json)
            : [];
    }

    /** CHỨC NĂNG: Gọi `ConversationMessengerContract::notifyChanged` an toàn không làm gãy luồng chính. */
    public function notifyChanged(int $conversationId): void
    {
        if (! app()->bound(ConversationMessengerContract::class)) {
            return;
        }

        try {
            /** @var ConversationMessengerContract $messenger */
            $messenger = app(ConversationMessengerContract::class);
            $messenger->notifyChanged($conversationId, 'order_notice_changed');
        } catch (Throwable $e) {
            report($e);
        }
    }
}
