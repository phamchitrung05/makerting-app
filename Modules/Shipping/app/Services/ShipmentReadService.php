<?php

namespace Modules\Shipping\Services;

use Modules\Core\Contracts\ShipmentReadContract;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShipmentItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `ShipmentReadContract` từ module Shipping.
 * =====================================================================
 *
 * Cung cấp dữ liệu chỉ đọc về phiếu giao hàng cho `Payment` và `CustomerStock`
 * thông qua `Core\Contracts\ShipmentReadContract`, giúp các module Tầng 3
 * không phải truy vấn trực tiếp bảng `shipments` / `shipment_items`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - existsActive(int $shipmentId): kiểm tra phiếu giao còn hiệu lực.
 * - codesByIds(array $shipmentIds): trả map `id => shipment_code`.
 * - listSummariesForPayment(?int $orderId, ?int $customerId, int $limit): danh sách đối soát thanh toán.
 * - listDispatchesWithItems(?int $orderId, array $customerStockIds): danh sách đợt giao kèm `items`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Các ID nguyên thủy từ caller.
 * - OUTPUT: Mảng thuần / bool chuẩn hóa.
 * =====================================================================
 */
class ShipmentReadService implements ShipmentReadContract
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra phiếu giao hàng tồn tại và chưa xóa mềm.
     * =====================================================================
     *
     * INPUT: int $shipmentId.
     * OUTPUT: bool.
     * =====================================================================
     */
    public function existsActive(int $shipmentId): bool
    {
        return Shipment::query()
            ->whereKey($shipmentId)
            ->exists();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu map `shipment_id => shipment_code` theo danh sách ID.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, string>.
     * =====================================================================
     */
    public function codesByIds(array $shipmentIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $shipmentIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return Shipment::withTrashed()
            ->whereIn('id', $ids)
            ->pluck('shipment_code', 'id')
            ->mapWithKeys(static fn ($code, $id): array => [(int) $id => (string) $code])
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách phiếu giao gọn phục vụ chọn đợt giao trên Payment.
     * =====================================================================
     *
     * INPUT: ?int $orderId, ?int $customerId, int $limit.
     * OUTPUT: list<array<string, mixed>>.
     * =====================================================================
     */
    public function listSummariesForPayment(?int $orderId = null, ?int $customerId = null, int $limit = 30): array
    {
        $query = Shipment::query()
            ->select(['id', 'shipment_code', 'order_id', 'customer_id', 'status', 'shipping_fee', 'tracking_code', 'created_at']);

        if ($orderId !== null) {
            $query->where(static function ($q) use ($orderId): void {
                $q->where('order_id', $orderId)
                    ->orWhereHas('items', static fn ($sub) => $sub->where('order_id', $orderId));
            });
        } elseif ($customerId !== null) {
            $query->where('customer_id', $customerId);
        }

        return $query
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get()
            ->map(static fn (Shipment $shipment): array => [
                'id'            => (int) $shipment->id,
                'shipment_code' => (string) $shipment->shipment_code,
                'order_id'      => $shipment->order_id ? (int) $shipment->order_id : null,
                'customer_id'   => $shipment->customer_id ? (int) $shipment->customer_id : null,
                'status'        => (string) $shipment->status,
                'shipping_fee'  => (float) $shipment->shipping_fee,
                'tracking_code' => $shipment->tracking_code,
                'created_at'    => $shipment->created_at?->toDateTimeString(),
            ])
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy danh sách đợt giao hiệu lực (khác `cancelled`) kèm `items` theo đơn/lô ký gửi.
     * =====================================================================
     *
     * INPUT: ?int $orderId, array<int, int> $customerStockIds.
     * OUTPUT: list<array<string, mixed>>.
     * =====================================================================
     */
    public function listDispatchesWithItems(?int $orderId, array $customerStockIds = []): array
    {
        $stockIds = array_values(array_unique(array_filter(array_map('intval', $customerStockIds), static fn (int $id): bool => $id > 0)));
        if ($orderId === null && $stockIds === []) {
            return [];
        }

        $shipments = Shipment::query()
            ->where('status', '!=', 'cancelled')
            ->where(static function ($query) use ($orderId, $stockIds): void {
                if ($orderId !== null) {
                    $query->where('order_id', $orderId);
                }
                if ($stockIds !== []) {
                    $method = $orderId !== null ? 'orWhereHas' : 'whereHas';
                    $query->{$method}('items', static fn ($sub) => $sub->whereIn('customer_stock_id', $stockIds));
                }
            })
            ->with(['items' => static fn ($q) => $q->orderBy('id')])
            ->orderBy('id')
            ->get();

        return $shipments
            ->map(static fn (Shipment $shipment): array => [
                'id'              => (int) $shipment->id,
                'shipment_code'   => (string) $shipment->shipment_code,
                'order_id'        => $shipment->order_id ? (int) $shipment->order_id : null,
                'shipping_method' => (string) $shipment->shipping_method,
                'carrier_name'    => $shipment->carrier_name,
                'tracking_code'   => $shipment->tracking_code,
                'shipping_fee'    => (float) $shipment->shipping_fee,
                'status'          => (string) $shipment->status,
                'dispatched_at'   => $shipment->dispatched_at?->toIso8601String(),
                'created_by'      => $shipment->created_by ? (int) $shipment->created_by : null,
                'created_at'      => $shipment->created_at?->toIso8601String(),
                'items'           => $shipment->items->map(static fn (ShipmentItem $item): array => [
                    'id'                => (int) $item->id,
                    'shipment_id'       => (int) $item->shipment_id,
                    'customer_stock_id' => $item->customer_stock_id ? (int) $item->customer_stock_id : null,
                    'order_item_id'     => $item->order_item_id ? (int) $item->order_item_id : null,
                    'product_name'      => (string) $item->product_name,
                    'variant_name'      => $item->variant_name,
                    'sku'               => $item->sku,
                    'unit'              => (string) ($item->unit ?: 'cái'),
                    'quantity'          => (int) $item->quantity,
                ])->values()->all(),
            ])
            ->values()
            ->all();
    }
}
