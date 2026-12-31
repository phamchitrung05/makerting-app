<?php

namespace Modules\Order\Services\DebtAlert;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\DTOs\DueDebtOrderDto;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderDebtAlert;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ truy vấn dùng chung tìm các đơn hàng đã giao quá hạn
 * nhưng khách chưa thanh toán đủ và xác định trạng thái đã báo nợ.
 * =====================================================================
 *
 * Dùng chung cho cả luồng gửi tin báo nợ (`OrderDebtAlertService`,
 * `SendOrderDebtAlertTool`) và công cụ tra cứu chỉ đọc (`ListDueDebtsTool`)
 * để đảm bảo hai nơi luôn thống nhất một công thức tính và sắp xếp.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - overdue(): tìm mọi đơn đã giao đủ `$days` ngày còn thiếu tiền (kể cả đã báo).
 * - alertedOrderIds(): lọc danh sách ID đơn đã được báo nợ thành công.
 * - unalerted(): lấy đơn quá hạn chưa báo nợ thành công (`overdue()` trừ `alertedOrderIds()`).
 * - isOrderEligibleForAlert(): kiểm tra lại điều kiện đơn sau khi khóa trong transaction.
 * - loadExistingAlerts(): nạp bản ghi `order_debt_alerts` theo lô ID tránh N+1 và giới hạn SQLite.
 * - resolveDeliveryStatuses(): đọc trạng thái gửi thật theo lô `message_id`.
 * =====================================================================
 */
class OverdueDebtOrderFinder
{
    /** Kích thước lô ID khi truy vấn `whereIn` để tránh vượt giới hạn tham số SQLite. */
    private const ID_CHUNK_SIZE = 500;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm mọi đơn đã giao đủ `$days` ngày mà khách còn thiếu tiền (kể cả đơn đã báo).
     * =====================================================================
     * INPUT : int $days — số ngày tính từ lúc giao hàng thực tế.
     * OUTPUT: Collection<int, DueDebtOrderDto> sắp ngày giao cũ nhất trước, rồi theo ID đơn tăng dần.
     * SIDE EFFECT: Chỉ đọc bảng `orders` và gọi `OrderDeliveryWorkflowContract::directDeliveredAtByOrderIds()`.
     * =====================================================================
     *
     * @return Collection<int, DueDebtOrderDto>
     */
    public function overdue(int $days): Collection
    {
        if (! app()->bound(OrderDeliveryWorkflowContract::class)) {
            return collect();
        }

        $candidates = Order::query()
            ->with('customer:id,name')
            ->where('status', '!=', OrderStatus::Cancelled->value)
            ->where(static function (Builder $query): void {
                $query->whereNull('payment_status')
                    ->orWhere('payment_status', '!=', OrderPaymentStatus::Refunded->value);
            })
            ->where(static function (Builder $query): void {
                $query->whereNull('order_type')
                    ->orWhere('order_type', '!=', OrderType::Consignment->value);
            })
            ->whereRaw('COALESCE(total_amount, 0) > COALESCE(paid_amount, 0)')
            ->get();

        if ($candidates->isEmpty()) {
            return collect();
        }

        $candidateIds = $candidates->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
        $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
        $deliveredAtMap = $deliveryWorkflow->directDeliveredAtByOrderIds($candidateIds);

        if ($deliveredAtMap === []) {
            return collect();
        }

        $cutoff = Carbon::now()->subDays($days);
        $dueItems = collect();

        foreach ($candidates as $order) {
            $deliveredAtRaw = $deliveredAtMap[$order->id] ?? null;
            if (! is_string($deliveredAtRaw) || trim($deliveredAtRaw) === '') {
                continue;
            }

            try {
                $deliveredAt = Carbon::parse($deliveredAtRaw);
            } catch (Throwable) {
                continue;
            }

            if (! $deliveredAt->lessThanOrEqualTo($cutoff)) {
                continue;
            }

            $remainingAmount = round((float) $order->total_amount - (float) $order->paid_amount, 2);
            if ($remainingAmount <= 0) {
                continue;
            }

            $dueItems->push(new DueDebtOrderDto($order, $deliveredAt, $remainingAmount));
        }

        return $dueItems
            ->sort(static function (DueDebtOrderDto $a, DueDebtOrderDto $b): int {
                $cmp = $a->deliveredAt->getTimestamp() <=> $b->deliveredAt->getTimestamp();
                if ($cmp !== 0) {
                    return $cmp;
                }

                return $a->order->id <=> $b->order->id;
            })
            ->values();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc các ID đơn đã được báo nợ thành công (có dòng `order_debt_alerts`
     * và lần gửi trước không `failed`; `message_id` null vẫn coi là đã báo).
     * =====================================================================
     * INPUT : list<int> $orderIds — danh sách ID đơn cần kiểm tra.
     * OUTPUT: list<int> — danh sách ID đơn đã báo nợ thành công.
     * SIDE EFFECT: Đọc bảng `order_debt_alerts` và gọi `ConversationMessengerContract::deliveryStatuses()`.
     * =====================================================================
     *
     * @param  list<int>  $orderIds
     * @return list<int>
     */
    public function alertedOrderIds(array $orderIds): array
    {
        $normalizedIds = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $orderIds)));
        if ($normalizedIds === []) {
            return [];
        }

        $existingAlerts = $this->loadExistingAlerts($normalizedIds);
        if ($existingAlerts->isEmpty()) {
            return [];
        }

        $messageIds = $existingAlerts
            ->pluck('message_id')
            ->filter(static fn ($id): bool => $id !== null && (int) $id > 0)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $deliveryStatuses = $this->resolveDeliveryStatuses($messageIds);

        $alertedIds = [];
        foreach ($normalizedIds as $orderId) {
            /** @var OrderDebtAlert|null $alert */
            $alert = $existingAlerts->get($orderId);
            if ($alert === null) {
                continue;
            }

            if ($alert->message_id === null) {
                $alertedIds[] = $orderId;
                continue;
            }

            $status = $deliveryStatuses[(int) $alert->message_id]['status'] ?? null;
            if ($status !== 'failed') {
                $alertedIds[] = $orderId;
            }
        }

        return $alertedIds;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm các đơn đã giao đủ `$days` ngày còn thiếu tiền và chưa báo nợ thành công.
     * =====================================================================
     * INPUT : int $days — số ngày tính từ lúc giao hàng thực tế.
     * OUTPUT: Collection<int, DueDebtOrderDto> sắp ngày giao cũ nhất trước, rồi theo ID đơn tăng dần.
     * SIDE EFFECT: Chỉ đọc DB và gọi contract đọc thời điểm giao / trạng thái gửi tin.
     * =====================================================================
     *
     * @return Collection<int, DueDebtOrderDto>
     */
    public function unalerted(int $days): Collection
    {
        $overdue = $this->overdue($days);
        if ($overdue->isEmpty()) {
            return collect();
        }

        $overdueIds = $overdue
            ->map(static fn (DueDebtOrderDto $item): int => (int) $item->order->id)
            ->all();

        $alertedLookup = array_flip($this->alertedOrderIds($overdueIds));

        return $overdue
            ->reject(static fn (DueDebtOrderDto $item): bool => isset($alertedLookup[(int) $item->order->id]))
            ->values();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra lại một đơn hàng sau khi khóa vẫn còn thuộc diện báo nợ.
     * =====================================================================
     * INPUT : Order $order.
     * OUTPUT: bool (`true` nếu chưa hủy, chưa hoàn tiền và không phải đơn ký gửi).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function isOrderEligibleForAlert(Order $order): bool
    {
        if ((string) $order->status === OrderStatus::Cancelled->value) {
            return false;
        }

        if ((string) $order->payment_status === OrderPaymentStatus::Refunded->value) {
            return false;
        }

        if ((string) $order->order_type === OrderType::Consignment->value) {
            return false;
        }

        return true;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp các dòng `order_debt_alerts` hiện có theo lô ID để tránh N+1 và giới hạn SQLite.
     * =====================================================================
     * INPUT : list<int> $orderIds.
     * OUTPUT: Collection<int, OrderDebtAlert> đánh khóa theo `order_id`.
     * SIDE EFFECT: Chỉ đọc bảng `order_debt_alerts`.
     * =====================================================================
     *
     * @param  list<int>  $orderIds
     * @return Collection<int, OrderDebtAlert>
     */
    private function loadExistingAlerts(array $orderIds): Collection
    {
        $alerts = collect();

        foreach (array_chunk($orderIds, self::ID_CHUNK_SIZE) as $chunk) {
            $rows = OrderDebtAlert::query()
                ->whereIn('order_id', $chunk)
                ->get(['id', 'order_id', 'message_id']);

            foreach ($rows as $row) {
                $alerts->put((int) $row->order_id, $row);
            }
        }

        return $alerts;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đọc trạng thái gửi thật của danh sách `message_id` qua contract hội thoại.
     * =====================================================================
     * INPUT : list<int> $messageIds.
     * OUTPUT: array<int, array{status: string, error: ?string}>.
     * SIDE EFFECT: Gọi `ConversationMessengerContract::deliveryStatuses()` nếu đã bind.
     * =====================================================================
     *
     * @param  list<int>  $messageIds
     * @return array<int, array{status: string, error: ?string}>
     */
    private function resolveDeliveryStatuses(array $messageIds): array
    {
        if ($messageIds === [] || ! app()->bound(ConversationMessengerContract::class)) {
            return [];
        }

        /** @var ConversationMessengerContract $messenger */
        $messenger = app(ConversationMessengerContract::class);
        $statuses = [];

        foreach (array_chunk($messageIds, self::ID_CHUNK_SIZE) as $chunk) {
            $statuses += $messenger->deliveryStatuses($chunk);
        }

        return $statuses;
    }
}
