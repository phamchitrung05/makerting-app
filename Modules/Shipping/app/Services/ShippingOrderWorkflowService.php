<?php

namespace Modules\Shipping\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderDeliveryStatus;
use Modules\Order\Models\Order;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `OrderDeliveryWorkflowContract` trong module `Shipping`.
 * =====================================================================
 *
 * Giúp `Order` xác nhận giao đơn 1 lần và đọc trạng thái các phiếu giao hàng
 * hoàn toàn thông qua Contract 1 chiều, không import trực tiếp Model/Service của `Shipping`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - confirmDirectOrderDelivery(int $orderId, ?int $userId = null): void.
 * - activeShipmentStatusesByOrderIds(array $orderIds): array<int, list<string>>.
 * - directDeliveredAtByOrderIds(array $orderIds): array<int, string>.
 * - applyDeliveryStatusFilter(Builder $query, string $deliveryStatus): Builder.
 * =====================================================================
 */
class ShippingOrderWorkflowService implements OrderDeliveryWorkflowContract
{
    public function __construct(
        private readonly ShippingService $shippingService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Chốt giao hàng cho đơn lấy 1 lần (`direct_order`).
     * =====================================================================
     */
    public function confirmDirectOrderDelivery(int $orderId, ?int $userId = null): void
    {
        /** @var Order $order */
        $order = Order::query()->with('items')->findOrFail($orderId);

        $activeShipments = Shipment::query()
            ->where('order_id', $order->id)
            ->lockForUpdate()
            ->orderByDesc('id')
            ->get();

        $hasDelivered = $activeShipments->contains(
            static fn (Shipment $shipment): bool => (string) $shipment->status === ShipmentStatus::Delivered->value,
        );
        if ($hasDelivered) {
            throw ValidationException::withMessages([
                'delivery' => ['Đơn hàng này đã được xác nhận giao hàng.'],
            ]);
        }

        $pendingShipment = $activeShipments->first(
            static fn (Shipment $shipment): bool => (string) $shipment->shipment_type === ShipmentType::DirectOrder->value,
        );

        if ($pendingShipment !== null) {
            $this->shippingService->updateStatus($pendingShipment, ShipmentStatus::Delivered->value, $userId, [
                'note' => 'Xác nhận đã giao từ phiếu trạng thái đơn hàng',
            ]);

            return;
        }

        $items = $order->relationLoaded('items') ? $order->items : $order->items()->get();
        $itemsPayload = $items->map(static fn ($item): array => [
            'order_item_id' => (int) $item->id,
            'quantity'      => max(1, (int) $item->quantity),
        ])->values()->all();

        if ($itemsPayload === []) {
            throw ValidationException::withMessages([
                'items' => ['Đơn hàng chưa có sản phẩm để tạo phiếu giao hàng.'],
            ]);
        }

        $this->shippingService->create([
            'shipment_type'        => ShipmentType::DirectOrder->value,
            'customer_id'          => $order->customer_id ? (int) $order->customer_id : null,
            'order_id'             => (int) $order->id,
            'shipping_method'      => (string) ($order->shipping_method ?: 'express'),
            'shipping_method_id'   => $order->shipping_method_id ? (int) $order->shipping_method_id : null,
            'shipping_driver_id'   => $order->shipping_driver_id ? (int) $order->shipping_driver_id : null,
            'driver_name'          => $order->driver_name,
            'driver_phone'         => $order->driver_phone,
            'driver_vehicle_plate' => $order->driver_vehicle_plate,
            'tracking_code'        => $order->shipping_tracking_code,
            'shipping_fee'         => 0,
            'status'               => ShipmentStatus::Delivered->value,
            'note'                 => 'Xác nhận đã giao từ phiếu trạng thái đơn hàng',
            'items'                => $itemsPayload,
        ], $userId);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Gom danh sách trạng thái phiếu giao còn hiệu lực theo nhiều `order_id`.
     * =====================================================================
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, list<string>>
     */
    public function activeShipmentStatusesByOrderIds(array $orderIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        $rows = Shipment::query()
            ->whereIn('order_id', $cleanIds)
            ->orderByDesc('id')
            ->get(['order_id', 'status']);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->order_id][] = (string) $row->status;
        }

        return $grouped;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy thời điểm giao mới nhất của các đơn có phiếu `direct_order` đã giao.
     * =====================================================================
     *
     * INPUT : array<int, int> $orderIds (chia lô 500 ID để tương thích giới hạn tham số SQLite).
     * OUTPUT: array<int, string> (map `order_id => ISO 8601`; thiếu `delivered_at` thì dùng `updated_at`).
     * SIDE EFFECT: Chỉ đọc bảng `shipments` (bỏ qua phiếu đã xóa mềm, khác `direct_order`, khác `delivered`).
     * =====================================================================
     *
     * @param  array<int, int>  $orderIds
     * @return array<int, string>
     */
    public function directDeliveredAtByOrderIds(array $orderIds): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        /** @var array<int, Carbon> $latestByOrderId */
        $latestByOrderId = [];

        foreach (array_chunk($cleanIds, 500) as $chunk) {
            $rows = Shipment::query()
                ->whereIn('order_id', $chunk)
                ->where('shipment_type', ShipmentType::DirectOrder->value)
                ->where('status', ShipmentStatus::Delivered->value)
                ->get(['order_id', 'delivered_at', 'updated_at']);

            foreach ($rows as $row) {
                $effectiveAt = $row->delivered_at ?? $row->updated_at;
                if ($effectiveAt === null) {
                    continue;
                }

                $orderId = (int) $row->order_id;
                if (! isset($latestByOrderId[$orderId]) || $effectiveAt->greaterThan($latestByOrderId[$orderId])) {
                    $latestByOrderId[$orderId] = $effectiveAt;
                }
            }
        }

        $result = [];
        foreach ($latestByOrderId as $orderId => $deliveredAt) {
            $result[$orderId] = $deliveredAt->toIso8601String();
        }

        return $result;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Áp bộ lọc trạng thái giao hàng (`OrderDeliveryStatus`: chưa giao / giao 1 phần / đã giao).
     * =====================================================================
     */
    public function applyDeliveryStatusFilter(Builder $query, string $deliveryStatus): Builder
    {
        $clean = trim($deliveryStatus);
        if ($clean === '' || $clean === 'all') {
            return $query;
        }

        $hasActiveShipment = static function ($sub, ?string $status = null): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->whereColumn('shipments.order_id', 'orders.id')
                ->whereNull('shipments.deleted_at');

            if ($status !== null) {
                $sub->where('shipments.status', $status);
            }
        };

        $hasNonDeliveredShipment = static function ($sub): void {
            $sub->selectRaw('1')
                ->from('shipments')
                ->whereColumn('shipments.order_id', 'orders.id')
                ->whereNull('shipments.deleted_at')
                ->where('shipments.status', '!=', ShipmentStatus::Delivered->value);
        };

        $hasCustomerStockCondition = static function ($sub, string $column): void {
            if (! class_exists(CustomerStock::class)) {
                $sub->whereRaw('1 = 0');

                return;
            }

            $sub->selectRaw('1')
                ->from('customer_stocks')
                ->whereColumn('customer_stocks.order_id', 'orders.id')
                ->where('customer_stocks.status', '!=', CustomerStockStatus::Cancelled->value)
                ->where("customer_stocks.{$column}", '>', 0);
        };

        return match ($clean) {
            OrderDeliveryStatus::Delivered->value => $query->where(static function (Builder $outer) use ($hasActiveShipment, $hasNonDeliveredShipment, $hasCustomerStockCondition): void {
                $outer->where(static function (Builder $shipQ) use ($hasActiveShipment, $hasNonDeliveredShipment, $hasCustomerStockCondition): void {
                    $shipQ->whereExists(static fn ($s) => $hasActiveShipment($s))
                        ->whereNotExists(static fn ($s) => $hasNonDeliveredShipment($s))
                        ->whereNotExists(static fn ($s) => $hasCustomerStockCondition($s, 'remaining_qty'));
                })->orWhere(static function (Builder $stockQ) use ($hasActiveShipment, $hasCustomerStockCondition): void {
                    $stockQ->whereNotExists(static fn ($s) => $hasActiveShipment($s))
                        ->whereExists(static fn ($s) => $hasCustomerStockCondition($s, 'delivered_qty'))
                        ->whereNotExists(static fn ($s) => $hasCustomerStockCondition($s, 'remaining_qty'));
                });
            }),

            OrderDeliveryStatus::Partial->value => $query->where(static function (Builder $outer) use ($hasActiveShipment, $hasNonDeliveredShipment, $hasCustomerStockCondition): void {
                $outer->where(static function (Builder $startedQ) use ($hasActiveShipment, $hasCustomerStockCondition): void {
                    $startedQ->whereExists(static fn ($s) => $hasActiveShipment($s, ShipmentStatus::Delivered->value))
                        ->orWhereExists(static fn ($s) => $hasCustomerStockCondition($s, 'delivered_qty'));
                })->where(static function (Builder $incompleteQ) use ($hasNonDeliveredShipment, $hasCustomerStockCondition): void {
                    $incompleteQ->whereExists(static fn ($s) => $hasNonDeliveredShipment($s))
                        ->orWhereExists(static fn ($s) => $hasCustomerStockCondition($s, 'remaining_qty'));
                });
            }),

            OrderDeliveryStatus::NotDelivered->value => $query
                ->whereNotExists(static fn ($s) => $hasActiveShipment($s, ShipmentStatus::Delivered->value))
                ->whereNotExists(static fn ($s) => $hasCustomerStockCondition($s, 'delivered_qty')),

            default => $query->whereRaw('1 = 0'),
        };
    }
}
