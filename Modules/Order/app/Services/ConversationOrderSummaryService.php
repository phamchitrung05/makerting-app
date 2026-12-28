<?php

namespace Modules\Order\Services;

use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cài đặt `ConversationOrderSummaryContract` — trả về
 * danh sách ngắn gọn các đơn hàng gần nhất (chưa hủy) gắn với đúng 1
 * `conversation_id` cho `OmniInbox` nạp vào ngữ cảnh AI.
 * =====================================================================
 */
class ConversationOrderSummaryService implements ConversationOrderSummaryContract
{
    public function recentOrdersForConversation(int $conversationId, int $limit = 3): array
    {
        if ($conversationId <= 0) {
            return [];
        }

        $safeLimit = max(1, min($limit, 5));

        $orders = Order::query()
            ->with(['items' => static fn ($q) => $q->orderBy('id')->limit(5)])
            ->where('conversation_id', $conversationId)
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->limit($safeLimit)
            ->get();

        $results = [];
        foreach ($orders as $order) {
            $statusEnum = OrderStatus::normalize($order->status);
            $paymentEnum = OrderPaymentStatus::tryFrom((string) $order->payment_status);

            $itemParts = [];
            foreach ($order->items as $item) {
                $qty = rtrim(rtrim(number_format((float) $item->quantity, 2, '.', ''), '0'), '.');
                $unit = trim((string) ($item->unit ?? ''));
                $name = trim((string) ($item->product_name ?? 'Sản phẩm'));
                $itemParts[] = trim("{$qty} {$unit} {$name}");
            }

            $results[] = [
                'id'                   => (int) $order->id,
                'order_code'           => (string) $order->order_code,
                'status'               => $statusEnum->value,
                'status_label'         => $statusEnum->label(),
                'payment_status'       => $paymentEnum?->label() ?? (string) $order->payment_status,
                'total_amount'         => (float) $order->total_amount,
                'expected_delivery_at' => $order->expected_delivery_at?->format('d/m/Y'),
                'items_summary'        => $itemParts !== [] ? implode('; ', $itemParts) : 'Chưa có chi tiết món',
                'updated_at'           => $order->updated_at?->format('d/m/Y H:i'),
            ];
        }

        return $results;
    }
}
