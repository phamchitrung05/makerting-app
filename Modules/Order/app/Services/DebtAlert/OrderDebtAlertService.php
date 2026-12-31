<?php

namespace Modules\Order\Services\DebtAlert;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\ConversationMessengerContract;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\DTOs\DueDebtOrderDto;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderDebtAlert;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ tìm đơn nợ quá hạn sau giao hàng và gửi tin
 * tổng hợp hằng ngày cho chủ shop vào phòng Điều hành.
 * =====================================================================
 *
 * Quy tắc nghiệp vụ:
 * - Xét mọi đơn còn thiếu tiền (kể cả đơn tại xưởng không có hội thoại),
 *   loại trừ đơn đã xóa mềm, đã hủy, hoàn tiền và đơn ký gửi.
 * - Mỗi đơn chỉ báo 1 lần; nếu lần báo trước bị `failed` thực tế thì cho báo lại.
 * - Mỗi tin gộp tối đa 20 đơn (cũ nhất trước); phần còn lại để hôm sau.
 * - Khóa đơn bằng `lockForUpdate()` trong transaction trước khi soạn & gửi tin.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - dueOrders(): lọc danh sách đơn đủ điều kiện báo nợ (sắp ngày giao cũ nhất trước).
 * - sendDailyAlert(): tổng hợp tối đa 20 đơn và gửi vào phòng Điều hành.
 * - status(): trả trạng thái phòng Điều hành và số đơn đến hạn báo nợ cho API.
 * - loadExistingAlerts(): nạp bản ghi `order_debt_alerts` theo lô ID tránh N+1 và giới hạn SQLite.
 * - resolveDeliveryStatuses(): đọc trạng thái gửi thật theo lô `message_id`.
 * - isOrderEligibleForAlert(): kiểm tra lại điều kiện đơn sau khi khóa trong transaction.
 * =====================================================================
 */
class OrderDebtAlertService
{
    /** Số đơn tối đa liệt kê trong một tin báo nợ hằng ngày. */
    public const MAX_ORDERS_PER_MESSAGE = 20;

    /** Kích thước lô ID khi truy vấn `whereIn` để tránh vượt giới hạn tham số SQLite. */
    private const ID_CHUNK_SIZE = 500;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm cấu hình tin báo đơn hàng và bộ soạn nội dung tin báo nợ.
     * =====================================================================
     * INPUT : OrderNoticeConfig $config, OrderDebtAlertMessageFormatter $formatter.
     * OUTPUT: instance OrderDebtAlertService.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly OrderNoticeConfig $config,
        private readonly OrderDebtAlertMessageFormatter $formatter,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm các đơn đã giao đủ số ngày cấu hình, còn thiếu tiền và chưa báo nợ thành công.
     * =====================================================================
     * INPUT : Không có (đọc số ngày quá hạn từ `OrderNoticeConfig::debtAlertDays()`).
     * OUTPUT: Collection<int, DueDebtOrderDto> sắp theo ngày giao cũ nhất trước.
     * SIDE EFFECT: Chỉ đọc DB và gọi contract đọc thời điểm giao / trạng thái gửi tin.
     * =====================================================================
     *
     * @return Collection<int, DueDebtOrderDto>
     */
    public function dueOrders(): Collection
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
        $existingAlerts = $this->loadExistingAlerts($candidateIds);

        $messageIds = $existingAlerts
            ->pluck('message_id')
            ->filter(static fn ($id): bool => $id !== null && (int) $id > 0)
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $deliveryStatuses = $this->resolveDeliveryStatuses($messageIds);

        $unalertedCandidates = $candidates->filter(
            static function (Order $order) use ($existingAlerts, $deliveryStatuses): bool {
                /** @var OrderDebtAlert|null $alert */
                $alert = $existingAlerts->get($order->id);
                if ($alert === null) {
                    return true;
                }

                if ($alert->message_id === null) {
                    return false;
                }

                return ($deliveryStatuses[(int) $alert->message_id]['status'] ?? null) === 'failed';
            },
        )->values();

        if ($unalertedCandidates->isEmpty()) {
            return collect();
        }

        $unalertedIds = $unalertedCandidates->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
        $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
        $deliveredAtMap = $deliveryWorkflow->directDeliveredAtByOrderIds($unalertedIds);

        if ($deliveredAtMap === []) {
            return collect();
        }

        $cutoff = Carbon::now()->subDays($this->config->debtAlertDays());
        $dueItems = collect();

        foreach ($unalertedCandidates as $order) {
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
     * CHỨC NĂNG: Gửi tin báo nợ hằng ngày (tối đa 20 đơn/tin) vào phòng Điều hành.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: array{sent: bool, reason: ?string, count: int, remaining: int}.
     * SIDE EFFECT: Khóa đơn, gọi `OwnerRoomMessengerContract::send()` và upsert bảng `order_debt_alerts`.
     * EXCEPTION/TRANSACTION: Chạy toàn bộ bước đọc lại, gửi và ghi nhận trong `DB::transaction`.
     * =====================================================================
     *
     * @return array{sent: bool, reason: ?string, count: int, remaining: int}
     */
    public function sendDailyAlert(): array
    {
        if (! $this->config->debtAlertEnabled()) {
            return [
                'sent'      => false,
                'reason'    => 'disabled',
                'count'     => 0,
                'remaining' => 0,
            ];
        }

        $dueOrders = $this->dueOrders();
        if ($dueOrders->isEmpty()) {
            return [
                'sent'      => false,
                'reason'    => 'nothing_due',
                'count'     => 0,
                'remaining' => 0,
            ];
        }

        if (! app()->bound(OwnerRoomMessengerContract::class)) {
            return [
                'sent'      => false,
                'reason'    => 'owner_room_missing',
                'count'     => 0,
                'remaining' => $dueOrders->count(),
            ];
        }

        /** @var OwnerRoomMessengerContract $ownerRoom */
        $ownerRoom = app(OwnerRoomMessengerContract::class);
        if ($ownerRoom->describeRoom() === null) {
            return [
                'sent'      => false,
                'reason'    => 'owner_room_missing',
                'count'     => 0,
                'remaining' => $dueOrders->count(),
            ];
        }

        $batch = $dueOrders->take(self::MAX_ORDERS_PER_MESSAGE)->values();
        $overflowCount = $dueOrders->count() - $batch->count();
        $days = $this->config->debtAlertDays();

        /** @var list<int> $batchOrderIds */
        $batchOrderIds = [];
        /** @var array<int, Carbon> $deliveredAtByOrderId */
        $deliveredAtByOrderId = [];

        foreach ($batch as $item) {
            $batchOrderIds[] = $item->order->id;
            $deliveredAtByOrderId[$item->order->id] = $item->deliveredAt;
        }

        return DB::transaction(function () use ($ownerRoom, $batchOrderIds, $deliveredAtByOrderId, $days, $overflowCount): array {
            $lockedOrders = Order::query()
                ->with('customer:id,name')
                ->whereIn('id', $batchOrderIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            /** @var list<DueDebtOrderDto> $eligibleItems */
            $eligibleItems = [];

            foreach ($batchOrderIds as $orderId) {
                /** @var Order|null $freshOrder */
                $freshOrder = $lockedOrders->get($orderId);
                if ($freshOrder === null || ! $this->isOrderEligibleForAlert($freshOrder)) {
                    continue;
                }

                $remainingAmount = round((float) $freshOrder->total_amount - (float) $freshOrder->paid_amount, 2);
                if ($remainingAmount <= 0) {
                    continue;
                }

                $eligibleItems[] = new DueDebtOrderDto(
                    $freshOrder,
                    $deliveredAtByOrderId[$orderId],
                    $remainingAmount,
                );
            }

            if ($eligibleItems === []) {
                return [
                    'sent'      => false,
                    'reason'    => 'nothing_due',
                    'count'     => 0,
                    'remaining' => $overflowCount,
                ];
            }

            $messageText = $this->formatter->format($eligibleItems, $days, $overflowCount);
            $sendResult = $ownerRoom->send($messageText);

            if (! ($sendResult['ok'] ?? false)) {
                return [
                    'sent'      => false,
                    'reason'    => $sendResult['reason'] ?? 'send_failed',
                    'count'     => 0,
                    'remaining' => count($eligibleItems) + $overflowCount,
                ];
            }

            $messageId = isset($sendResult['message_id']) ? (int) $sendResult['message_id'] : null;
            $alertedAt = Carbon::now();
            $storageTimezone = (string) config('app.timezone', 'UTC');

            foreach ($eligibleItems as $item) {
                OrderDebtAlert::query()->updateOrCreate(
                    ['order_id' => $item->order->id],
                    [
                        'remaining_amount' => $item->remainingAmount,
                        'delivered_at'     => $item->deliveredAt->copy()->timezone($storageTimezone),
                        'message_id'       => $messageId,
                        'alerted_at'       => $alertedAt,
                    ],
                );
            }

            return [
                'sent'      => true,
                'reason'    => null,
                'count'     => count($eligibleItems),
                'remaining' => $overflowCount,
            ];
        });
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả trạng thái sẵn sàng của phòng Điều hành và số đơn nợ đến hạn báo.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: array{room_available: bool, room_label: ?string, due_count: int}.
     * SIDE EFFECT: Chỉ đọc trạng thái phòng và đếm đơn đến hạn.
     * =====================================================================
     *
     * @return array{room_available: bool, room_label: ?string, due_count: int}
     */
    public function status(): array
    {
        $room = app()->bound(OwnerRoomMessengerContract::class)
            ? app(OwnerRoomMessengerContract::class)->describeRoom()
            : null;

        return [
            'room_available' => $room !== null,
            'room_label'     => $room['label'] ?? null,
            'due_count'      => $this->dueOrders()->count(),
        ];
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

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra lại một đơn hàng sau khi khóa vẫn còn thuộc diện báo nợ.
     * =====================================================================
     * INPUT : Order $order.
     * OUTPUT: bool (`true` nếu chưa hủy, chưa hoàn tiền và không phải đơn ký gửi).
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function isOrderEligibleForAlert(Order $order): bool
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
}
