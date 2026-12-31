<?php

namespace Modules\Order\Services\CustomerNotice;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Jobs\PrepareOrderCustomerNoticeJob;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý thao tác nhân viên bấm Gửi hoặc Hủy tin thông báo đơn hàng.
 * =====================================================================
 *
 * Bảo đảm tính toàn vẹn khi nhân viên thao tác:
 * - Chống bấm gửi trùng 2 lần bằng `lockForUpdate` trong `DB::transaction`.
 * - Cho phép gửi lại khi tin `sent` nhưng trạng thái gửi thật ở kênh chat là `failed`.
 * - Đơn đã hủy/hoàn tiền/mất hội thoại -> lưu `skipped` trước khi báo lỗi 422.
 * - Số tiền hoặc cách nhận hàng đổi sau khi soạn -> lưu về `scheduled`, soạn lại rồi báo lỗi 422.
 * Đường hệ thống tự gửi nằm ở `OrderCustomerNoticeAutoSender`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - send(): duyệt gửi (hoặc gửi lại khi lỗi) một tin thông báo đơn hàng.
 * - cancel(): hủy tin đang `scheduled` hoặc `awaiting_approval`.
 * - canSendOrResend() / cannotSendMessage(): helper nội bộ.
 * =====================================================================
 */
class OrderCustomerNoticeActionService
{
    /** CHỨC NĂNG: Tiêm phần thao tác dòng tin dùng chung với đường tự gửi. INPUT: OrderCustomerNoticeRowGuard. OUTPUT: instance. */
    public function __construct(
        private readonly OrderCustomerNoticeRowGuard $rows,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực hiện gửi (hoặc gửi lại khi gửi thật bị lỗi) tin thông báo đã soạn cho khách.
     * =====================================================================
     *
     * INPUT:
     * - $notice (OrderCustomerNotice): bản ghi tin thông báo cần gửi.
     * - $userId (?int): ID nhân viên bấm gửi.
     *
     * OUTPUT: OrderCustomerNotice — bản ghi đã cập nhật sang `sent`.
     * SIDE EFFECT:
     * - Cập nhật `order_customer_notices` (`sent`, hoặc lưu `skipped`/`scheduled` trước khi báo lỗi).
     * - Gọi `ConversationMessengerContract::sendStaffApproved` và `notifyChanged`.
     * - Có thể dispatch `PrepareOrderCustomerNoticeJob` sau commit nếu dữ liệu đơn đã đổi.
     * EXCEPTION/TRANSACTION: Ném `ValidationException` (key `notice`) sau khi transaction đã lưu thay đổi cần thiết.
     * =====================================================================
     */
    public function send(OrderCustomerNotice $notice, ?int $userId): OrderCustomerNotice
    {
        $deferredError = null;
        $shouldRecompose = false;
        $sentSuccessfully = false;

        /** @var OrderCustomerNotice $updated */
        $updated = DB::transaction(function () use (
            $notice,
            $userId,
            &$deferredError,
            &$shouldRecompose,
            &$sentSuccessfully,
        ): OrderCustomerNotice {
            /** @var OrderCustomerNotice $locked */
            $locked = $this->rows->lock((int) $notice->id, true);

            if (! $this->canSendOrResend($locked)) {
                $deferredError = $this->cannotSendMessage($locked);

                return $locked;
            }

            $type = $locked->typeEnum();
            if ($type === null) {
                $deferredError = 'Loại tin thông báo đơn hàng không hợp lệ.';

                return $locked;
            }

            $precheck = $this->rows->checkOrderAndContent($locked, $type);
            if ($precheck['state'] === 'skipped') {
                $deferredError = $precheck['error'];

                return $locked;
            }

            if ($precheck['state'] === 'recompose') {
                $shouldRecompose = true;
                $deferredError = $precheck['error'];

                return $locked;
            }

            /** @var Order $order */
            $order = $precheck['order'];

            if (! app()->bound(ConversationMessengerContract::class)) {
                $deferredError = 'Kênh gửi tin nhắn hiện chưa sẵn sàng.';

                return $locked;
            }

            /** @var ConversationMessengerContract $messenger */
            $messenger = app(ConversationMessengerContract::class);
            $sendResult = $messenger->sendStaffApproved(
                (int) $order->conversation_id,
                (string) ($locked->content ?? ''),
                $this->rows->attachments($locked),
                $userId,
            );

            if (empty($sendResult['ok'])) {
                $deferredError = trim((string) ($sendResult['message'] ?? ''))
                    ?: 'Không thể gửi tin nhắn vào hội thoại này.';

                return $locked;
            }

            $this->rows->markAsSent(
                $locked,
                (int) $order->conversation_id,
                $userId,
                isset($sendResult['message_id']) ? (int) $sendResult['message_id'] : null,
            );
            $sentSuccessfully = true;

            return $locked;
        });

        if ($shouldRecompose) {
            PrepareOrderCustomerNoticeJob::dispatch((int) $updated->id)->afterCommit();
        }

        if ($deferredError !== null) {
            throw ValidationException::withMessages([
                'notice' => [$deferredError],
            ]);
        }

        if ($sentSuccessfully && (int) $updated->conversation_id > 0) {
            $this->rows->notifyChanged((int) $updated->conversation_id);
        }

        return $updated;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Hủy tin thông báo đang ở trạng thái chờ soạn hoặc chờ shop gửi.
     * =====================================================================
     *
     * INPUT:
     * - $notice (OrderCustomerNotice): bản ghi cần hủy.
     * - $userId (?int): ID nhân viên thao tác (tùy chọn).
     *
     * OUTPUT: OrderCustomerNotice — bản ghi đã chuyển sang `cancelled`.
     * SIDE EFFECT: Cập nhật `status = cancelled`, xóa `auto_send_at`/`hold_reason` và gọi `notifyChanged`.
     * EXCEPTION/TRANSACTION: Khóa dòng trong `DB::transaction`; ném `ValidationException` (422) nếu sai trạng thái.
     * =====================================================================
     */
    public function cancel(OrderCustomerNotice $notice, ?int $userId = null): OrderCustomerNotice
    {
        /** @var OrderCustomerNotice $updated */
        $updated = DB::transaction(function () use ($notice): OrderCustomerNotice {
            /** @var OrderCustomerNotice $locked */
            $locked = $this->rows->lock((int) $notice->id, true);

            $cancellable = [
                OrderNoticeStatus::Scheduled->value,
                OrderNoticeStatus::AwaitingApproval->value,
            ];

            if (! in_array((string) $locked->status, $cancellable, true)) {
                throw ValidationException::withMessages([
                    'notice' => ['Chỉ có thể hủy tin đang chờ soạn hoặc chờ shop gửi.'],
                ]);
            }

            $locked->status = OrderNoticeStatus::Cancelled->value;
            $locked->auto_send_at = null;
            $locked->hold_reason = null;
            $locked->save();

            return $locked;
        });

        if ((int) $updated->conversation_id > 0) {
            $this->rows->notifyChanged((int) $updated->conversation_id);
        }

        return $updated;
    }

    /** CHỨC NĂNG: Kiểm tra dòng tin đang `awaiting_approval` hoặc `sent` nhưng gửi thật bị `failed`. */
    private function canSendOrResend(OrderCustomerNotice $locked): bool
    {
        if ($locked->status === OrderNoticeStatus::AwaitingApproval->value) {
            return true;
        }

        if ($locked->status !== OrderNoticeStatus::Sent->value) {
            return false;
        }

        if (! $locked->message_id || ! app()->bound(ConversationMessengerContract::class)) {
            return false;
        }

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);
        $statuses = $messenger->deliveryStatuses([(int) $locked->message_id]);
        $deliveryStatus = $statuses[(int) $locked->message_id]['status'] ?? null;

        return $deliveryStatus === 'failed';
    }

    /** CHỨC NĂNG: Trả thông báo lỗi tiếng Việt tương ứng khi trạng thái tin không cho phép bấm gửi. */
    private function cannotSendMessage(OrderCustomerNotice $locked): string
    {
        return match ((string) $locked->status) {
            OrderNoticeStatus::Sent->value       => 'Tin thông báo này đã được gửi cho khách.',
            OrderNoticeStatus::Scheduled->value  => 'Tin thông báo đang chờ soạn nội dung, chưa thể gửi.',
            OrderNoticeStatus::Cancelled->value  => 'Tin thông báo này đã bị hủy.',
            OrderNoticeStatus::Superseded->value => 'Tin thông báo này đã được thay bằng tin Đã giao.',
            OrderNoticeStatus::Skipped->value    => 'Tin thông báo này đã bị bỏ qua.',
            default                              => 'Trạng thái tin thông báo không hợp lệ để gửi.',
        };
    }

}
