<?php

namespace Modules\Shipping\Services;

use Illuminate\Validation\ValidationException;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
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
 * - confirmDirectOrderDelivery(Order $order, ?int $userId = null): void.
 * - activeShipmentStatusesByOrderIds(array $orderIds): array<int, list<string>>.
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
    public function confirmDirectOrderDelivery(Order $order, ?int $userId = null): void
    {
        $activeShipments = Shipment::query()
            ->where('order_id', $order->id)
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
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
            ->where('status', '!=', ShipmentStatus::Cancelled->value)
            ->orderByDesc('id')
            ->get(['order_id', 'status']);

        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row->order_id][] = (string) $row->status;
        }

        return $grouped;
    }
}
