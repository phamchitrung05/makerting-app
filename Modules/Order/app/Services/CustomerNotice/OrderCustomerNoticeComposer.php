<?php

namespace Modules\Order\Services\CustomerNotice;

use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Services\OrderQuoteImageService;
use RuntimeException;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service soạn nội dung, khóa chữ ký dữ liệu và đính kèm ảnh
 * cho tin thông báo đơn hàng (`OrderCustomerNoticeComposer`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - contentKey(): tạo chuỗi khóa chỉ phụ thuộc dữ liệu ảnh hưởng nội dung tin.
 * - skipReason(): xác định mã lý do bỏ qua tin khi đơn hủy, hoàn tiền hoặc mất hội thoại.
 * - skipReasonLabel(): chuyển mã `skip_reason` thành nhãn tiếng Việt cho giao diện.
 * - holdReasonLabel(): chuyển mã `hold_reason` thành nhãn tiếng Việt giải thích lý do dừng tự gửi.
 * - compose(): soạn lời nhắn tiếng Việt và tạo ảnh đơn (nếu giao xong còn công nợ).
 * - isPickup() / formatVnd() / renderOrderImageAttachment(): helper nội bộ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Order` và `OrderNoticeType`.
 * - OUTPUT: Chuỗi khóa `content_key`, mã `skip_reason`, hoặc mảng `{content, attachments}`.
 * =====================================================================
 */
class OrderCustomerNoticeComposer
{
    /** CHỨC NĂNG: Tiêm service dựng ảnh phiếu đơn (khi còn công nợ) và nơi đọc mẫu tin trong cài đặt. */
    public function __construct(
        private readonly OrderQuoteImageService $quoteImageService,
        private readonly OrderNoticeConfig $config,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh khóa nhận diện các dữ liệu của đơn hàng ảnh hưởng trực tiếp tới nội dung tin.
     * =====================================================================
     *
     * INPUT:
     * - $order (Order): đơn hàng hiện hành.
     * - $type (OrderNoticeType): loại tin thông báo (`completed` | `delivered`).
     *
     * OUTPUT: string — `completed:pickup|shipping` hoặc `delivered:<total>:<paid>`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function contentKey(Order $order, OrderNoticeType $type): string
    {
        if ($type === OrderNoticeType::Completed) {
            return 'completed:' . ($this->isPickup($order) ? 'pickup' : 'shipping');
        }

        $total = (int) round((float) ($order->total_amount ?? 0));
        $paid = (int) round((float) ($order->paid_amount ?? 0));

        return sprintf('delivered:%d:%d', $total, $paid);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn hàng có thuộc diện phải bỏ qua không gửi tin hay không.
     * =====================================================================
     *
     * INPUT: Order $order, OrderNoticeType $type.
     * OUTPUT: ?string — `'order_cancelled'`, `'order_refunded'`, `'conversation_missing'` hoặc `null`.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function skipReason(Order $order, OrderNoticeType $type): ?string
    {
        if ($order->trashed() || (string) $order->status === OrderStatus::Cancelled->value) {
            return 'order_cancelled';
        }

        if ((string) $order->payment_status === 'refunded') {
            return 'order_refunded';
        }

        if (! $order->conversation_id || (int) $order->conversation_id <= 0) {
            return 'conversation_missing';
        }

        return null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển mã `skip_reason` thành nhãn tiếng Việt hiển thị cho nhân viên.
     * =====================================================================
     *
     * INPUT: ?string $reason.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public static function skipReasonLabel(?string $reason): ?string
    {
        $clean = trim((string) $reason);
        if ($clean === '') {
            return null;
        }

        return match ($clean) {
            'order_cancelled'      => 'Đơn hàng đã bị hủy',
            'order_refunded'       => 'Đơn hàng đã hoàn tiền',
            'conversation_missing' => 'Đơn hàng không còn hội thoại gắn kèm',
            default                => 'Không đủ điều kiện gửi tin',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển mã `hold_reason` thành nhãn tiếng Việt giải thích lý do dừng tự gửi.
     * =====================================================================
     *
     * INPUT: ?string $reason.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public static function holdReasonLabel(?string $reason): ?string
    {
        $clean = trim((string) $reason);
        if ($clean === '') {
            return null;
        }

        return match ($clean) {
            'human_takeover'      => 'Đoạn chat đang để Nhân viên tiếp quản',
            'ai_draft'            => 'Đoạn chat đang để AI Soạn nháp',
            'delivery_reverted'   => 'Phiếu giao không còn ở trạng thái Đã giao',
            'order_not_completed' => 'Đơn không còn ở trạng thái Hoàn thành',
            'channel_inactive'    => 'Kênh chat đang tắt',
            'channel_unavailable' => 'Kênh gửi tin chưa sẵn sàng',
            'reply_window_closed' => 'Đã quá hạn trả lời miễn phí của kênh chat',
            default               => 'Hệ thống chưa tự gửi được',
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Soạn lời nhắn tiếng Việt và danh sách đính kèm ảnh đơn theo trạng thái đơn.
     * =====================================================================
     *
     * INPUT:
     * - $order (Order): đơn hàng dùng để lấy số tiền và hình thức nhận hàng.
     * - $type (OrderNoticeType): loại thông báo (`completed` | `delivered`).
     *
     * OUTPUT: array{content: string, attachments: list<array<string, mixed>>}.
     * SIDE EFFECT: Gọi `OrderQuoteImageService` lưu ảnh phiếu đơn (`mode='order'`) khi đơn
     *              đã giao còn thiếu tiền; nếu tạo ảnh lỗi thì `report()` và lùi về mẫu không ảnh.
     * =====================================================================
     */
    public function compose(Order $order, OrderNoticeType $type): array
    {
        if ($type === OrderNoticeType::Completed) {
            $templateKey = $this->isPickup($order) ? 'completed_pickup' : 'completed_shipping';

            return [
                'content'     => $this->config->template($templateKey),
                'attachments' => [],
            ];
        }

        $total = (float) ($order->total_amount ?? 0);
        $paid = (float) ($order->paid_amount ?? 0);
        $remaining = (int) round(max(0.0, $total - $paid));

        if ($remaining <= 0) {
            return [
                'content'     => $this->config->template('delivered_paid'),
                'attachments' => [],
            ];
        }

        $formattedRemaining = $this->formatVnd($remaining);
        $attachment = $this->renderOrderImageAttachment($order);

        if ($attachment !== null) {
            $content = str_replace('{con_lai}', $formattedRemaining, $this->config->template('delivered_unpaid'));

            return [
                'content'     => $content,
                'attachments' => [$attachment],
            ];
        }

        $content = str_replace('{con_lai}', $formattedRemaining, $this->config->template('delivered_unpaid_without_image'));

        return [
            'content'     => $content,
            'attachments' => [],
        ];
    }

    /**
     * CHỨC NĂNG: Xác định đơn hàng có nhận tại cửa hàng (`pickup` hoặc `null`) hay không.
     * INPUT: Order $order. OUTPUT: bool.
     */
    private function isPickup(Order $order): bool
    {
        $method = trim((string) ($order->shipping_method ?? ''));

        return $method === '' || $method === 'pickup';
    }

    /**
     * CHỨC NĂNG: Định dạng số tiền VNĐ phân tách hàng nghìn bằng dấu chấm kèm hậu tố `đ` (vd `208.000đ`).
     * INPUT: int $amount. OUTPUT: string.
     */
    private function formatVnd(int $amount): string
    {
        return number_format($amount, 0, ',', '.') . 'đ';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng và lưu ảnh phiếu đơn hàng (`mode='order'`), bắt mọi ngoại lệ an toàn.
     * =====================================================================
     *
     * INPUT: Order $order.
     * OUTPUT: ?array{type: string, media_asset_id: ?int, url: string, name: string, mime: string}.
     * SIDE EFFECT: Tạo MediaAsset qua `OrderQuoteImageService`; gọi `report()` nếu thất bại.
     * =====================================================================
     */
    private function renderOrderImageAttachment(Order $order): ?array
    {
        try {
            $document = $this->quoteImageService->buildDocumentFromOrder($order, 'order');
            $extraMeta = [
                'order_id'          => (int) $order->id,
                'order_code'        => (string) $order->order_code,
                'mode'              => 'order',
                'source_updated_at' => (string) $order->updated_at,
            ];

            $rendered = $this->quoteImageService->renderAndStore($document, $extraMeta);
            if (empty($rendered['ok']) || empty($rendered['url'])) {
                report(new RuntimeException(sprintf(
                    'Không tạo được ảnh đơn hàng #%s cho tin thông báo khách.',
                    (string) $order->order_code,
                )));

                return null;
            }

            $fallbackName = sprintf('Don-hang-%s.png', (string) $order->order_code);
            $rawName = trim((string) ($rendered['name'] ?? $rendered['title'] ?? ''));

            return [
                'type'           => 'image',
                'media_asset_id' => isset($rendered['media_asset_id']) ? (int) $rendered['media_asset_id'] : null,
                'url'            => (string) $rendered['url'],
                'name'           => $rawName !== '' ? $rawName : $fallbackName,
                'mime'           => (string) ($rendered['mime'] ?? 'image/png'),
            ];
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
