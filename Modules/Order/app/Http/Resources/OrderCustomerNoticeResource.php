<?php

namespace Modules\Order\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Models\OrderCustomerNotice;
use Modules\Order\Services\CustomerNotice\OrderCustomerNoticeComposer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: JSON Resource định dạng dữ liệu tin thông báo đơn hàng (`OrderCustomerNoticeResource`).
 * =====================================================================
 *
 * Kết hợp trạng thái lưu trong `order_customer_notices` với trạng thái gửi thật
 * từ `ConversationMessengerContract::deliveryStatuses()` (được nạp batch một lần
 * cho toàn bộ danh sách) để trả nhãn hiển thị, màu sắc và quyền thao tác chính xác.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận model `OrderCustomerNotice` và thông tin `deliveryInfo` đã tra sẵn.
 * - fetchDeliveryMap(): nạp batch trạng thái gửi thật một lần cho cả tập bản ghi.
 * - toArray(): chuẩn hóa payload JSON trả về cho Frontend.
 *
 * @mixin OrderCustomerNotice
 * =====================================================================
 */
class OrderCustomerNoticeResource extends JsonResource
{
    /**
     * CHỨC NĂNG: Khởi tạo resource kèm kết quả trạng thái gửi thật đã nạp theo batch.
     *
     * @param  OrderCustomerNotice  $resource
     * @param  array{status?: ?string, error?: ?string}|null  $deliveryInfo
     */
    public function __construct($resource, private readonly ?array $deliveryInfo = null)
    {
        parent::__construct($resource);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp trạng thái gửi thật theo batch một lần duy nhất cho danh sách tin thông báo.
     * =====================================================================
     *
     * INPUT: iterable<int, OrderCustomerNotice> $notices.
     * OUTPUT: array<int, array{status: string, error: ?string}>.
     * SIDE EFFECT: Gọi `ConversationMessengerContract::deliveryStatuses()` tối đa 1 lần.
     * =====================================================================
     *
     * @param  iterable<int, OrderCustomerNotice>  $notices
     * @return array<int, array{status: string, error: ?string}>
     */
    public static function fetchDeliveryMap(iterable $notices): array
    {
        if (! app()->bound(ConversationMessengerContract::class)) {
            return [];
        }

        $messageIds = [];
        foreach ($notices as $item) {
            if ($item instanceof OrderCustomerNotice && $item->message_id && (int) $item->message_id > 0) {
                $messageIds[] = (int) $item->message_id;
            }
        }

        $messageIds = array_values(array_unique($messageIds));
        if ($messageIds === []) {
            return [];
        }

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);

        return $messenger->deliveryStatuses($messageIds);
    }

    /**
     * CHỨC NĂNG: Biến đổi bản ghi `OrderCustomerNotice` sang cấu trúc mảng JSON chuẩn.
     * INPUT: Request $request.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $typeEnum = $this->typeEnum();
        $statusEnum = $this->statusEnum();
        $rawStatus = (string) $this->status;

        $deliveryStatus = $this->deliveryInfo['status'] ?? null;
        $deliveryError = $this->deliveryInfo['error'] ?? null;

        $statusLabel = $statusEnum?->label() ?? $rawStatus;
        $statusColor = $statusEnum?->color() ?? 'secondary';

        if ($rawStatus === OrderNoticeStatus::AwaitingApproval->value && $this->auto_send_at !== null) {
            $statusLabel = 'Chờ tự gửi';
            $statusColor = 'info';
        } elseif ($rawStatus === OrderNoticeStatus::Sent->value) {
            if ($deliveryStatus === 'failed') {
                $statusLabel = 'Gửi lỗi';
                $statusColor = 'error';
            } elseif ($deliveryStatus === 'pending') {
                $statusLabel = 'Đang gửi';
            }
        }

        $attachments = [];
        if (is_array($this->attachments_json)) {
            foreach ($this->attachments_json as $attachment) {
                if (! is_array($attachment) || empty($attachment['url'])) {
                    continue;
                }

                $attachments[] = [
                    'url'  => (string) $attachment['url'],
                    'name' => (string) ($attachment['name'] ?? ''),
                ];
            }
        }

        $canSend = $rawStatus === OrderNoticeStatus::AwaitingApproval->value;
        $canCancel = in_array($rawStatus, [
            OrderNoticeStatus::Scheduled->value,
            OrderNoticeStatus::AwaitingApproval->value,
        ], true);
        $canResend = $rawStatus === OrderNoticeStatus::Sent->value && $deliveryStatus === 'failed';

        return [
            'id'                => (int) $this->id,
            'order_id'          => (int) $this->order_id,
            'order_code'        => $this->order?->order_code,
            'type'              => (string) $this->type,
            'type_label'        => $typeEnum?->label() ?? (string) $this->type,
            'status'            => $rawStatus,
            'status_label'      => $statusLabel,
            'status_color'      => $statusColor,
            'content'           => $this->content,
            'attachments'       => $attachments,
            'scheduled_at'      => $this->scheduled_at?->toIso8601String(),
            'prepared_at'       => $this->prepared_at?->toIso8601String(),
            'auto_send_at'      => $this->auto_send_at?->toIso8601String(),
            'sent_at'           => $this->sent_at?->toIso8601String(),
            'is_auto_sent'      => $rawStatus === OrderNoticeStatus::Sent->value && $this->sent_by === null,
            'delivery_status'   => $deliveryStatus,
            'delivery_error'    => $deliveryError,
            'hold_reason_label' => OrderCustomerNoticeComposer::holdReasonLabel($this->hold_reason),
            'skip_reason_label' => OrderCustomerNoticeComposer::skipReasonLabel($this->skip_reason),
            'can_send'          => $canSend,
            'can_cancel'        => $canCancel,
            'can_resend'        => $canResend,
        ];
    }
}
