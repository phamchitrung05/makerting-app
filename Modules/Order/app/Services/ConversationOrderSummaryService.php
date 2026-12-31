<?php

namespace Modules\Order\Services;

use Modules\Core\Contracts\ConversationOrderSummaryContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderDeliveryStatus;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cài đặt `ConversationOrderSummaryContract` — trả về
 * danh sách ngắn gọn các đơn hàng gần nhất (chưa hủy) gắn với đúng 1
 * `conversation_id` cho `OmniInbox` nạp vào ngữ cảnh AI.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - recentOrdersForConversation(): lấy tóm tắt đơn gồm tổng tiền, đã trả, còn lại, trạng thái giao hàng.
 * - hasRecentConfirmedOrder(): kiểm tra hội thoại có đơn đã xác nhận trong N ngày gần đây.
 * - resolveShipmentStatusesByOrderIds(): lấy trạng thái phiếu giao 1 lần cho cả danh sách đơn.
 * - resolveDeliveryStatus(): suy ra `OrderDeliveryStatus` theo quy tắc của `OrderResource`.
 * =====================================================================
 */
class ConversationOrderSummaryService implements ConversationOrderSummaryContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy tối đa `$limit` đơn hàng gần nhất (chưa hủy) của hội thoại,
     * kèm số tiền đã trả, còn lại và trạng thái giao hàng tổng hợp.
     * =====================================================================
     * INPUT : int $conversationId, int $limit (mặc định 3, giới hạn 1..5).
     * OUTPUT: list<array<string, mixed>>.
     * SIDE EFFECT: Không có (chỉ đọc).
     * =====================================================================
     */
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

        if ($orders->isEmpty()) {
            return [];
        }

        $shipmentStatusesByOrder = $this->resolveShipmentStatusesByOrderIds(
            $orders->pluck('id')->map(static fn ($id): int => (int) $id)->values()->all()
        );

        $results = [];
        foreach ($orders as $order) {
            $statusEnum = OrderStatus::normalize($order->status);
            $paymentEnum = OrderPaymentStatus::tryFrom((string) $order->payment_status);

            $totalAmount = (float) $order->total_amount;
            $paidAmount = (float) ($order->paid_amount ?? 0);
            $remainingAmount = (float) max(0.0, $totalAmount - $paidAmount);
            $deliveryStatusEnum = $this->resolveDeliveryStatus($shipmentStatusesByOrder[(int) $order->id] ?? []);

            $itemParts = [];
            foreach ($order->items as $item) {
                $qty = rtrim(rtrim(number_format((float) $item->quantity, 2, '.', ''), '0'), '.');
                $unit = trim((string) ($item->unit ?? ''));
                $name = trim((string) ($item->product_name ?? 'Sản phẩm'));
                $itemParts[] = trim("{$qty} {$unit} {$name}");
            }

            $results[] = [
                'id'                    => (int) $order->id,
                'order_code'            => (string) $order->order_code,
                'status'                => $statusEnum->value,
                'status_label'          => $statusEnum->label(),
                'payment_status'        => $paymentEnum?->label() ?? (string) $order->payment_status,
                'total_amount'          => $totalAmount,
                'paid_amount'           => $paidAmount,
                'remaining_amount'      => $remainingAmount,
                'delivery_status'       => $deliveryStatusEnum->value,
                'delivery_status_label' => $deliveryStatusEnum->label(),
                'expected_delivery_at'  => $order->expected_delivery_at?->format('d/m/Y'),
                'items_summary'         => $itemParts !== [] ? implode('; ', $itemParts) : 'Chưa có chi tiết món',
                'updated_at'            => $order->updated_at?->format('d/m/Y H:i'),
            ];
        }

        return $results;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách trạng thái phiếu giao đang hoạt động theo từng `order_id`
     * trong 1 lượt gọi qua `OrderDeliveryWorkflowContract`.
     * =====================================================================
     * INPUT : list<int> $orderIds.
     * OUTPUT: array<int, list<string>> (rỗng nếu contract chưa bind).
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  list<int>  $orderIds
     * @return array<int, list<string>>
     */
    protected function resolveShipmentStatusesByOrderIds(array $orderIds): array
    {
        if (
            $orderIds === []
            || ! interface_exists(OrderDeliveryWorkflowContract::class)
            || ! app()->bound(OrderDeliveryWorkflowContract::class)
        ) {
            return [];
        }

        /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
        $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);

        return $deliveryWorkflow->activeShipmentStatusesByOrderIds($orderIds);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Suy ra `OrderDeliveryStatus` từ danh sách trạng thái phiếu giao
     * theo đúng quy tắc tổng hợp của `OrderResource`.
     * =====================================================================
     * INPUT : array<int, mixed> $rawStatuses.
     * OUTPUT: OrderDeliveryStatus (`not_delivered` / `partial` / `delivered`).
     * SIDE EFFECT: Không có.
     * =====================================================================
     *
     * @param  array<int, mixed>  $rawStatuses
     */
    protected function resolveDeliveryStatus(array $rawStatuses): OrderDeliveryStatus
    {
        $statuses = collect($rawStatuses)->map(static fn ($v): string => (string) $v);
        $hasAnyShipment = $statuses->isNotEmpty();
        $hasDeliveredShipment = $statuses->contains('delivered');
        $hasNonDeliveredShipment = $statuses->contains(static fn (string $s): bool => $s !== 'delivered');

        if ($hasAnyShipment && ! $hasNonDeliveredShipment) {
            return OrderDeliveryStatus::Delivered;
        }

        if ($hasDeliveredShipment) {
            return OrderDeliveryStatus::Partial;
        }

        return OrderDeliveryStatus::NotDelivered;
    }

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại có đơn `pending`/`processing`/`completed` được cập nhật
     * trong `$withinDays` ngày gần đây. Không dựa vào `confirmed_at` vì cột này trống khi đơn sang `pending`.
     *
     * INPUT: int $conversationId, int $withinDays. OUTPUT: bool. SIDE EFFECT: Không có.
     */
    public function hasRecentConfirmedOrder(int $conversationId, int $withinDays = 30): bool
    {
        if ($conversationId <= 0) {
            return false;
        }

        return Order::query()
            ->where('conversation_id', $conversationId)
            ->whereIn('status', [
                OrderStatus::Pending->value,
                OrderStatus::Processing->value,
                OrderStatus::Completed->value,
            ])
            ->where('updated_at', '>=', now()->subDays(max(1, $withinDays)))
            ->exists();
    }
}
