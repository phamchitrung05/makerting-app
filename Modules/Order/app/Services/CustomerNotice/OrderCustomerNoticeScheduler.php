<?php

namespace Modules\Order\Services\CustomerNotice;

use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Enums\OrderNoticeMode;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service lên lịch tin thông báo đơn hàng cho khách (`OrderCustomerNoticeScheduler`).
 * =====================================================================
 *
 * Tiếp nhận yêu cầu lên lịch khi đơn sang `completed` hoặc `delivered`, kiểm tra
 * điều kiện hợp lệ (loại tin không bị tắt trong cài đặt, đơn lấy 1 lần, có `conversation_id`, chưa hủy),
 * đảm bảo mỗi đơn mỗi loại chỉ có tối đa 1 bản ghi và thay thế (`superseded`)
 * tin `completed` chưa gửi khi có tin `delivered`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - schedule(): kiểm tra điều kiện và tạo bản ghi `scheduled` trong `DB::transaction`.
 * - isEligibleOrder(): xác thực đơn hàng đủ điều kiện tạo tin thông báo.
 * - alreadyDelivered(): nhận biết đơn đã có tin Đã giao, khi đó không báo Làm xong nữa.
 * - notifyChanged(): báo màn hình chat tải lại thẻ tin.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `orderId` (int) và `OrderNoticeType`.
 * - OUTPUT: `?OrderCustomerNotice` (null nếu bỏ qua, hoặc bản ghi mới/cũ).
 * =====================================================================
 */
class OrderCustomerNoticeScheduler
{
    /** CHỨC NĂNG: Tiêm nơi đọc cài đặt tin báo đơn hàng. INPUT: OrderNoticeConfig. OUTPUT: instance. */
    public function __construct(
        private readonly OrderNoticeConfig $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Lên lịch một tin thông báo trạng thái đơn hàng sau khoảng trễ cấu hình.
     * =====================================================================
     *
     * INPUT:
     * - $orderId (int): ID đơn hàng cần thông báo.
     * - $type (OrderNoticeType): loại thông báo (`completed` | `delivered`).
     *
     * OUTPUT: ?OrderCustomerNotice — trả `null` nếu không đủ điều kiện, trả dòng cũ nếu đã có.
     * SIDE EFFECT: Ghi bảng `order_customer_notices`; nếu là `delivered` thì chuyển tin
     *              `completed` đang `scheduled`/`awaiting_approval` sang `superseded`.
     * EXCEPTION/TRANSACTION: Thực thi trong `DB::transaction` kèm khóa dòng đơn hàng và `createOrFirst`.
     * =====================================================================
     */
    public function schedule(int $orderId, OrderNoticeType $type): ?OrderCustomerNotice
    {
        if ($this->config->mode($type) === OrderNoticeMode::Off) {
            return null;
        }

        $order = Order::query()->find($orderId);
        if (! $this->isEligibleOrder($order)) {
            return null;
        }

        $notice = DB::transaction(function () use ($orderId, $type): ?OrderCustomerNotice {
            $lockedOrder = Order::query()
                ->whereKey($orderId)
                ->lockForUpdate()
                ->first();

            if (! $this->isEligibleOrder($lockedOrder)) {
                return null;
            }

            $existing = OrderCustomerNotice::query()
                ->where('order_id', (int) $lockedOrder->id)
                ->where('type', $type->value)
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            // Shop xác nhận giao trước rồi mới bấm Hoàn thành: khách đã nhận hàng, không báo "làm xong" nữa.
            if ($type === OrderNoticeType::Completed && $this->alreadyDelivered((int) $lockedOrder->id)) {
                return null;
            }

            $scheduledAt = now()->addMinutes($this->config->delayMinutes());

            $notice = OrderCustomerNotice::query()->createOrFirst(
                [
                    'order_id' => (int) $lockedOrder->id,
                    'type'     => $type->value,
                ],
                [
                    'conversation_id' => (int) $lockedOrder->conversation_id,
                    'status'          => OrderNoticeStatus::Scheduled->value,
                    'scheduled_at'    => $scheduledAt,
                ],
            );

            if ($type === OrderNoticeType::Delivered && $notice->wasRecentlyCreated) {
                OrderCustomerNotice::query()
                    ->where('order_id', (int) $lockedOrder->id)
                    ->where('type', OrderNoticeType::Completed->value)
                    ->whereIn('status', [
                        OrderNoticeStatus::Scheduled->value,
                        OrderNoticeStatus::AwaitingApproval->value,
                    ])
                    ->update([
                        'status' => OrderNoticeStatus::Superseded->value,
                    ]);
            }

            return $notice;
        });

        if ($notice !== null && $notice->wasRecentlyCreated) {
            $this->notifyChanged((int) $notice->conversation_id);
        }

        return $notice;
    }

    /**
     * CHỨC NĂNG: Kiểm tra đơn đã có tin loại Đã giao hay chưa (bất kể trạng thái tin).
     * INPUT: int $orderId. OUTPUT: bool.
     */
    private function alreadyDelivered(int $orderId): bool
    {
        return OrderCustomerNotice::query()
            ->where('order_id', $orderId)
            ->where('type', OrderNoticeType::Delivered->value)
            ->exists();
    }

    /**
     * CHỨC NĂNG: Báo màn hình chat đang mở tải lại thẻ tin; lỗi realtime không làm hỏng việc lên lịch.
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng có đủ điều kiện để lên lịch tin thông báo hay không.
     * =====================================================================
     *
     * INPUT: ?Order $order.
     * OUTPUT: bool.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function isEligibleOrder(?Order $order): bool
    {
        if ($order === null) {
            return false;
        }

        if (! $order->conversation_id || (int) $order->conversation_id <= 0) {
            return false;
        }

        if ((string) $order->order_type === OrderType::Consignment->value) {
            return false;
        }

        if ((string) $order->status === OrderStatus::Cancelled->value) {
            return false;
        }

        return true;
    }
}
