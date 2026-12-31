<?php

namespace Modules\Order\Services\CustomerNotice;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderNoticeMode;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Jobs\PrepareOrderCustomerNoticeJob;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Hệ thống tự gửi tin báo khách đã đến giờ (`OrderCustomerNoticeAutoSender`).
 * =====================================================================
 *
 * Tự dời khi đang trong giờ nghỉ hoặc shop vừa chat tay; giữ lại chờ shop bấm khi
 * đoạn chat không ở chế độ tự động, trạng thái đơn đã bị đổi lại hoặc kênh không gửi được.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sendAutomatically(): xử lý một tin đến giờ tự gửi.
 * - holdAfterFailure(): dừng tự gửi khi job lỗi bất ngờ, tránh thử lại mỗi phút.
 * - holdNotice() / detectAutoSendGuardHoldReason() / resolveStaffActiveRetryAt(): helper nội bộ.
 * =====================================================================
 */
class OrderCustomerNoticeAutoSender
{
    /** CHỨC NĂNG: Tiêm nơi đọc cài đặt và phần thao tác dòng tin dùng chung. INPUT: 2 service. OUTPUT: instance. */
    public function __construct(
        private readonly OrderNoticeConfig $config,
        private readonly OrderCustomerNoticeRowGuard $rows,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Hệ thống tự gửi tin `awaiting_approval` đã đến hạn `auto_send_at`.
     * =====================================================================
     *
     * INPUT : int $noticeId.
     * OUTPUT: void. Không ném `ValidationException`.
     * SIDE EFFECT: Cập nhật trạng thái / `auto_send_at` / `hold_reason`, gọi `sendAutomatic`,
     *              có thể dispatch `PrepareOrderCustomerNoticeJob` và phát `notifyChanged` sau commit.
     * TRANSACTION: Khóa dòng `order_customer_notices` bằng `lockForUpdate` trong `DB::transaction`.
     * =====================================================================
     */
    public function sendAutomatically(int $noticeId): void
    {
        $shouldRecompose = false;
        $changed = false;
        $conversationIds = [];

        DB::transaction(function () use (
            $noticeId,
            &$shouldRecompose,
            &$changed,
            &$conversationIds,
        ): void {
            $locked = $this->rows->lock($noticeId);
            if ($locked === null) {
                return;
            }

            $previousConversationId = (int) $locked->conversation_id;

            // 1. Không còn awaiting_approval, auto_send_at rỗng hoặc chưa tới giờ -> dừng.
            if (
                $locked->status !== OrderNoticeStatus::AwaitingApproval->value
                || $locked->auto_send_at === null
                || $locked->auto_send_at->isFuture()
            ) {
                return;
            }

            $type = $locked->typeEnum();
            if ($type === null) {
                $this->holdNotice($locked, 'invalid_type');
                $changed = true;
                $conversationIds = [$previousConversationId];

                return;
            }

            // 2. Chế độ không còn Auto -> trả về chờ shop bấm như manual.
            if ($this->config->mode($type) !== OrderNoticeMode::Auto) {
                $locked->auto_send_at = null;
                $locked->hold_reason = null;
                $locked->save();

                $changed = true;
                $conversationIds = [$previousConversationId];

                return;
            }

            // 3. Đang rơi vào khung giờ nghỉ -> dời auto_send_at tới hết giờ nghỉ.
            $now = now();
            $nextAllowed = $this->config->nextAllowedSendAt($now->copy())->utc();
            if ($nextAllowed->gt($now)) {
                $locked->auto_send_at = $nextAllowed;
                $locked->save();

                $changed = true;
                $conversationIds = [$previousConversationId];

                return;
            }

            // 4. Kiểm tra điều kiện bỏ qua hoặc đơn đã đổi số tiền/cách nhận hàng.
            $precheck = $this->rows->checkOrderAndContent($locked, $type);
            if ($precheck['state'] === 'skipped') {
                $changed = true;
                $conversationIds = [$previousConversationId];

                return;
            }

            if ($precheck['state'] === 'recompose') {
                $shouldRecompose = true;
                $changed = true;
                $conversationIds = [$previousConversationId];

                return;
            }

            /** @var Order $order */
            $order = $precheck['order'];
            $conversationIds = [$previousConversationId, (int) $order->conversation_id];

            // 5. Chống bấm nhầm trạng thái giao hàng hoặc hoàn thành (chỉ áp dụng cho đường tự gửi).
            $guardHoldReason = $this->detectAutoSendGuardHoldReason($order, $type);
            if ($guardHoldReason !== null) {
                $this->holdNotice($locked, $guardHoldReason);
                $changed = true;

                return;
            }

            // 6. Contract nhắn tin chưa sẵn sàng -> giữ lại chờ shop.
            if (! app()->bound(ConversationMessengerContract::class)) {
                $this->holdNotice($locked, 'channel_unavailable');
                $changed = true;

                return;
            }

            // 7. Gọi gửi tự động qua kênh hội thoại.
            /** @var ConversationMessengerContract $messenger */
            $messenger = app(ConversationMessengerContract::class);
            $sendResult = $messenger->sendAutomatic(
                (int) $order->conversation_id,
                (string) ($locked->content ?? ''),
                $this->rows->attachments($locked),
            );

            if (! empty($sendResult['ok'])) {
                $this->rows->markAsSent(
                    $locked,
                    (int) $order->conversation_id,
                    null,
                    isset($sendResult['message_id']) ? (int) $sendResult['message_id'] : null,
                );
            } elseif (($sendResult['reason'] ?? null) === 'staff_active') {
                $locked->auto_send_at = $this->resolveStaffActiveRetryAt($sendResult['retry_at'] ?? null, $now);
                $locked->hold_reason = null;
                $locked->save();
            } else {
                $this->holdNotice($locked, (string) ($sendResult['reason'] ?? ''));
            }

            $changed = true;
        });

        if ($shouldRecompose) {
            PrepareOrderCustomerNoticeJob::dispatch($noticeId)->afterCommit();
        }

        if ($changed) {
            foreach (array_unique($conversationIds) as $conversationId) {
                if ($conversationId > 0) {
                    $this->rows->notifyChanged($conversationId);
                }
            }
        }
    }

    /**
     * CHỨC NĂNG: Dừng tự gửi và để tin chờ shop khi job tự gửi lỗi bất ngờ (transaction đã rollback, tin chưa đi).
     * INPUT: int $noticeId. OUTPUT: void. SIDE EFFECT: ghi `hold_reason`, báo màn hình chat.
     */
    public function holdAfterFailure(int $noticeId): void
    {
        $conversationId = DB::transaction(function () use ($noticeId): int {
            $locked = $this->rows->lock($noticeId);
            if (
                $locked === null
                || $locked->status !== OrderNoticeStatus::AwaitingApproval->value
                || $locked->auto_send_at === null
            ) {
                return 0;
            }

            $this->holdNotice($locked, 'send_failed');

            return (int) $locked->conversation_id;
        });

        if ($conversationId > 0) {
            $this->rows->notifyChanged($conversationId);
        }
    }

    /** CHỨC NĂNG: Dừng tự gửi và giữ tin ở `awaiting_approval` kèm mã `hold_reason`. */
    private function holdNotice(OrderCustomerNotice $locked, string $reason): void
    {
        $clean = trim($reason);
        $locked->auto_send_at = null;
        $locked->hold_reason = $clean !== '' ? mb_substr($clean, 0, 60) : 'send_failed';
        $locked->save();
    }

    /** CHỨC NĂNG: Kiểm tra phiếu giao bị hoàn tác hoặc đơn không còn `completed` để giữ tin lại. */
    private function detectAutoSendGuardHoldReason(Order $order, OrderNoticeType $type): ?string
    {
        if ($type === OrderNoticeType::Delivered && app()->bound(OrderDeliveryWorkflowContract::class)) {
            /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
            $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
            $deliveredMap = $deliveryWorkflow->directDeliveredAtByOrderIds([(int) $order->id]);

            if (! array_key_exists((int) $order->id, $deliveredMap)) {
                return 'delivery_reverted';
            }
        }

        if ($type === OrderNoticeType::Completed && (string) $order->status !== OrderStatus::Completed->value) {
            return 'order_not_completed';
        }

        return null;
    }

    /** CHỨC NĂNG: Tính mốc tự gửi lại (UTC) khi nhân viên vừa chat tay (`staff_active`). */
    private function resolveStaffActiveRetryAt(mixed $rawRetryAt, Carbon $now): Carbon
    {
        $candidate = null;

        if (is_string($rawRetryAt) && trim($rawRetryAt) !== '') {
            try {
                $parsed = Carbon::parse($rawRetryAt)->utc();
                if ($parsed->gt($now)) {
                    $candidate = $parsed;
                }
            } catch (Throwable) {
                $candidate = null;
            }
        }

        $candidate ??= $now->copy()->utc()->addMinutes(5);

        return $this->config->nextAllowedSendAt($candidate)->utc();
    }
}
