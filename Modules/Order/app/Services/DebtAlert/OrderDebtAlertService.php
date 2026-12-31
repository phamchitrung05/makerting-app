<?php

namespace Modules\Order\Services\DebtAlert;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\OwnerRoomMessengerContract;
use Modules\Order\DTOs\DueDebtOrderDto;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderDebtAlert;
use Modules\Order\Services\CustomerNotice\OrderNoticeConfig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ tìm đơn nợ quá hạn sau giao hàng và gửi tin
 * tổng hợp cho chủ shop vào phòng Điều hành.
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
 * - dueOrders(): lọc danh sách đơn đủ điều kiện báo nợ theo cấu hình ngày hiện tại.
 * - sendDailyAlert(): kiểm tra bật/tắt cấu hình hằng ngày rồi gọi `sendAlert()`.
 * - sendAlert(): tổng hợp tối đa 20 đơn theo `$days` và gửi vào phòng mặc định hoặc `$roomId`.
 * - previewAlert(): dựng trước nội dung tin báo nợ sẽ gửi mà không gửi và không ghi DB.
 * =====================================================================
 */
class OrderDebtAlertService
{
    /** Số đơn tối đa liệt kê trong một tin báo nợ hằng ngày. */
    public const MAX_ORDERS_PER_MESSAGE = 20;

    /**
     * =====================================================================
     * CHỨC NĂNG: Tiêm cấu hình tin báo đơn hàng, bộ soạn tin và bộ truy vấn đơn nợ quá hạn.
     * =====================================================================
     * INPUT : OrderNoticeConfig $config, OrderDebtAlertMessageFormatter $formatter, OverdueDebtOrderFinder $finder.
     * OUTPUT: instance OrderDebtAlertService.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function __construct(
        private readonly OrderNoticeConfig $config,
        private readonly OrderDebtAlertMessageFormatter $formatter,
        private readonly OverdueDebtOrderFinder $finder,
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
        return $this->finder->unalerted($this->config->debtAlertDays());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gửi tin báo nợ hằng ngày (tối đa 20 đơn/tin) vào phòng Điều hành mặc định.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: array{sent: bool, reason: ?string, count: int, remaining: int}.
     * SIDE EFFECT: Nếu cấu hình bật, ủy quyền sang `sendAlert()` để gửi tin và ghi `order_debt_alerts`.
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

        return $this->sendAlert($this->config->debtAlertDays());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp tối đa 20 đơn quá hạn theo `$days` và gửi tin báo nợ vào phòng Điều hành.
     * =====================================================================
     * INPUT : int $days — ngưỡng số ngày sau giao hàng; ?int $roomId — ID phòng cụ thể (null = phòng mặc định).
     * OUTPUT: array{sent: bool, reason: ?string, count: int, remaining: int}.
     * SIDE EFFECT: Khóa đơn, gọi `OwnerRoomMessengerContract::send()` hoặc `sendToRoom()` và upsert `order_debt_alerts`.
     * EXCEPTION/TRANSACTION: Chạy toàn bộ bước đọc lại, gửi và ghi nhận trong `DB::transaction`.
     * =====================================================================
     *
     * @return array{sent: bool, reason: ?string, count: int, remaining: int}
     */
    public function sendAlert(int $days, ?int $roomId = null): array
    {
        $dueOrders = $this->finder->unalerted($days);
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
        if ($roomId === null && $ownerRoom->describeRoom() === null) {
            return [
                'sent'      => false,
                'reason'    => 'owner_room_missing',
                'count'     => 0,
                'remaining' => $dueOrders->count(),
            ];
        }

        $batch = $dueOrders->take(self::MAX_ORDERS_PER_MESSAGE)->values();
        $overflowCount = $dueOrders->count() - $batch->count();

        /** @var list<int> $batchOrderIds */
        $batchOrderIds = [];
        /** @var array<int, Carbon> $deliveredAtByOrderId */
        $deliveredAtByOrderId = [];

        foreach ($batch as $item) {
            $batchOrderIds[] = $item->order->id;
            $deliveredAtByOrderId[$item->order->id] = $item->deliveredAt;
        }

        return DB::transaction(function () use ($ownerRoom, $roomId, $batchOrderIds, $deliveredAtByOrderId, $days, $overflowCount): array {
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
                if ($freshOrder === null || ! $this->finder->isOrderEligibleForAlert($freshOrder)) {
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
            $sendResult = $roomId !== null
                ? $ownerRoom->sendToRoom($roomId, $messageText)
                : $ownerRoom->send($messageText);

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
     * CHỨC NĂNG: Dựng nội dung xem trước tin báo nợ (tối đa 20 đơn), không gửi và không ghi DB.
     * =====================================================================
     * INPUT : int $days — ngưỡng số ngày sau giao hàng.
     * OUTPUT: array{text: ?string, count: int, remaining: int}.
     * SIDE EFFECT: Chỉ đọc DB và contract lấy ngày giao / trạng thái tin; không gửi, không ghi DB.
     * =====================================================================
     *
     * @return array{text: ?string, count: int, remaining: int}
     */
    public function previewAlert(int $days): array
    {
        $dueOrders = $this->finder->unalerted($days);
        if ($dueOrders->isEmpty()) {
            return [
                'text'      => null,
                'count'     => 0,
                'remaining' => 0,
            ];
        }

        $batch = $dueOrders->take(self::MAX_ORDERS_PER_MESSAGE)->values();
        $overflowCount = $dueOrders->count() - $batch->count();
        $items = $batch->all();

        return [
            'text'      => $this->formatter->format($items, $days, $overflowCount),
            'count'     => count($items),
            'remaining' => $overflowCount,
        ];
    }
}
