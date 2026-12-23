<?php

namespace Modules\Order\Services;

use Illuminate\Database\Eloquent\Builder;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `CustomerOrderSummaryContract` từ module Order.
 * =====================================================================
 *
 * Cung cấp dữ liệu tổng hợp đơn hàng, lịch sử đơn gần nhất và kiểm tra
 * ràng buộc xóa khách hàng cho module `Customer` (Tầng 1) theo chiều phụ
 * thuộc 1 chiều `Order -> Customer`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - applyListMetrics(Builder $query): gắn `withCount('orders')` và `withSum` tổng chi tiêu.
 * - summaryForCustomer(int $customerId): tính `orders_count` và `total_spent`.
 * - recentOrdersForCustomer(int $customerId, int $limit): danh sách đơn cho API `CustomerController::show`.
 * - recentOrdersByCustomers(array $customerIds, int $limit): danh sách đơn theo lô cho AI `CustomerQueryEntity`.
 * - hasAnyOrders(int $customerId): kiểm tra tồn tại đơn hàng kể cả soft-deleted.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Query Builder hoặc ID khách hàng từ `Customer`.
 * - OUTPUT: Mảng thuần / bool tuân thủ `CustomerOrderSummaryContract`.
 * =====================================================================
 */
class OrderCustomerSummaryService implements CustomerOrderSummaryContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Gắn `orders_count` và `total_spent` (không tính đơn hủy) lên query `Customer`.
     * =====================================================================
     *
     * INPUT: Builder $query.
     * OUTPUT: void.
     * =====================================================================
     */
    public function applyListMetrics(Builder $query): void
    {
        $query->withCount('orders')
            ->withSum(['orders as total_spent' => static function ($q): void {
                $q->whereNotIn('status', [OrderStatus::Draft->value, OrderStatus::Cancelled->value]);
            }], 'total_amount');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tính tổng số đơn và tổng chi tiêu (loại trừ đơn hủy) của 1 khách hàng.
     * =====================================================================
     *
     * INPUT: int $customerId.
     * OUTPUT: array{orders_count: int, total_spent: float}.
     * =====================================================================
     */
    public function summaryForCustomer(int $customerId): array
    {
        $row = Order::query()
            ->where('customer_id', $customerId)
            ->selectRaw('COUNT(*) as orders_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN status NOT IN (?, ?) THEN total_amount ELSE 0 END), 0) as total_spent', [OrderStatus::Draft->value, OrderStatus::Cancelled->value])
            ->first();

        return [
            'orders_count' => (int) ($row?->orders_count ?? 0),
            'total_spent'  => round((float) ($row?->total_spent ?? 0), 2),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đơn hàng gần đây của 1 khách cho API chi tiết Customer.
     * =====================================================================
     *
     * INPUT: int $customerId, int $limit.
     * OUTPUT: list<array<string, mixed>>.
     * =====================================================================
     */
    public function recentOrdersForCustomer(int $customerId, int $limit = 50): array
    {
        return Order::query()
            ->where('customer_id', $customerId)
            ->withCount('items')
            ->latest('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static function (Order $order): array {
                $statusEnum = $order->statusEnum();
                $payEnum = $order->paymentStatusEnum();

                return [
                    'id'                   => (int) $order->id,
                    'order_code'           => $order->order_code,
                    'status'               => $statusEnum->value,
                    'status_label'         => $statusEnum->label(),
                    'status_color'         => $statusEnum->color(),
                    'payment_status'       => $payEnum->value,
                    'payment_status_label' => $payEnum->label(),
                    'payment_status_color' => $payEnum->color(),
                    'total_amount'         => (float) $order->total_amount,
                    'paid_amount'          => (float) $order->paid_amount,
                    'items_count'          => (int) ($order->items_count ?? 0),
                    'created_at'           => $order->created_at?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đơn hàng gần đây theo lô khách hàng phục vụ AI query_data.
     * =====================================================================
     *
     * INPUT: list<int> $customerIds, int $limit.
     * OUTPUT: array<int, list<array<string, mixed>>>.
     * =====================================================================
     */
    public function recentOrdersByCustomers(array $customerIds, int $limit = 20): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $customerIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        $safeLimit = max(1, $limit);
        $grouped = [];

        $orders = Order::query()
            ->whereIn('customer_id', $ids)
            ->latest('id')
            ->get();

        foreach ($orders as $order) {
            $cid = (int) $order->customer_id;
            if (! isset($grouped[$cid])) {
                $grouped[$cid] = [];
            }
            if (count($grouped[$cid]) >= $safeLimit) {
                continue;
            }

            $grouped[$cid][] = [
                'id'             => (int) $order->id,
                'order_code'     => $order->order_code,
                'status'         => $order->statusEnum()->value,
                'status_label'   => $order->statusEnum()->label(),
                'payment_status' => $order->paymentStatusEnum()->value,
                'payment_label'  => $order->paymentStatusEnum()->label(),
                'total_amount'   => (float) $order->total_amount,
                'paid_amount'    => (float) $order->paid_amount,
                'created_at'     => $order->created_at?->toIso8601String(),
            ];
        }

        return $grouped;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra khách hàng có đơn hàng liên kết nào (kể cả đã xóa mềm) không.
     * =====================================================================
     *
     * INPUT: int $customerId.
     * OUTPUT: bool.
     * =====================================================================
     */
    public function hasAnyOrders(int $customerId): bool
    {
        return Order::query()
            ->withTrashed()
            ->where('customer_id', $customerId)
            ->exists();
    }
}
