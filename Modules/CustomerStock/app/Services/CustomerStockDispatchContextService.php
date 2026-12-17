<?php

namespace Modules\CustomerStock\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Order\Services\OrderPricingService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tổng hợp ngữ cảnh & lịch sử phiếu xuất/thu cho dialog Xuất hàng ký gửi.
 * =====================================================================
 *
 * Tách logic tổng hợp chéo bảng (`shipments`, `shipment_items`, `payments`, `users`)
 * khỏi `CustomerStockService` để đảm bảo mỗi Service < 450 dòng và đọc dữ liệu
 * an toàn qua `DB::table` mà không tạo phụ thuộc import ngược lên Shipping/Payment.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - dispatchContext(CustomerStock $stock): tổng hợp khách hàng, đơn nguồn, tồn từng lô, KPI và lịch sử đợt xuất.
 * - resolveDispatchReceipts(?int $orderId, array $stockItems): gom từng đợt xuất kèm tiền hàng/DV/ship và trạng thái thu.
 * - mapShipmentLineItems(Collection $shipItems, array $byStockId, array $byOrderItemId): tính tiền hàng & dịch vụ từng đợt.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `CustomerStock` làm mốc đơn hàng ký gửi.
 * - OUTPUT: Mảng ngữ cảnh chuẩn cho `CustomerStockDispatchDialog`.
 * =====================================================================
 */
class CustomerStockDispatchContextService
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp dữ liệu phục vụ dialog Xuất hàng cho khách theo lô ký gửi & đơn nguồn.
     * =====================================================================
     *
     * INPUT: CustomerStock $stock.
     * OUTPUT: array{customer: ?array, order: ?array, items: list<array>, dispatch_receipts: list<array>, summary: array}.
     * SIDE EFFECT: Chỉ đọc DB (`customer_stocks`, `order_items`, `orders`, `customers`, `shipments`, `payments`).
     * =====================================================================
     */
    public function dispatchContext(CustomerStock $stock): array
    {
        $stock->loadMissing(['customer', 'order', 'orderItem']);

        $order = $stock->order;
        $customer = $stock->customer ?? $order?->customer;

        $siblingStocks = $stock->order_id
            ? CustomerStock::query()
                ->with(['orderItem'])
                ->where('order_id', (int) $stock->order_id)
                ->where('status', '!=', CustomerStockStatus::Cancelled->value)
                ->orderBy('id')
                ->get()
            : collect([$stock]);

        if ($siblingStocks->isEmpty()) {
            $siblingStocks = collect([$stock]);
        }

        $serviceFeePerUnitRate = class_exists(OrderPricingService::class)
            ? (float) OrderPricingService::SERVICE_FEE_PER_UNIT
            : 170.0;

        $totalRemainingQty = 0;
        $totalRemainingProductValue = 0.0;
        $totalItemsServiceFee = 0.0;

        $items = $siblingStocks->map(function (CustomerStock $row) use (
            $serviceFeePerUnitRate,
            &$totalRemainingQty,
            &$totalRemainingProductValue,
            &$totalItemsServiceFee,
        ): array {
            $statusEnum = $row->statusEnum();
            $initialQty = max(0, (int) $row->initial_qty);
            $deliveredQty = max(0, (int) $row->delivered_qty);
            $remainingQty = max(0, (int) $row->remaining_qty);
            $unitPrice = max(0.0, (float) ($row->orderItem?->unit_price ?? 0));
            $specNote = $this->nullableTrim($row->orderItem?->specifications_note);
            $feePerUnit = $specNote !== null ? $serviceFeePerUnitRate : 0.0;

            $remainingProductValue = round($remainingQty * $unitPrice, 2);
            $remainingServiceFee = round($remainingQty * $feePerUnit, 2);
            $itemTotalServiceFee = round($initialQty * $feePerUnit, 2);

            $totalRemainingQty += $remainingQty;
            $totalRemainingProductValue += $remainingProductValue;
            $totalItemsServiceFee += $itemTotalServiceFee;

            return [
                'id'                      => (int) $row->id,
                'order_id'                => (int) $row->order_id,
                'order_item_id'           => (int) $row->order_item_id,
                'product_id'              => $row->product_id ? (int) $row->product_id : null,
                'product_variant_id'      => $row->product_variant_id ? (int) $row->product_variant_id : null,
                'product_name'            => (string) $row->product_name,
                'variant_name'            => $row->variant_name,
                'sku'                     => $row->sku,
                'unit'                    => (string) ($row->unit ?: 'cái'),
                'initial_qty'             => $initialQty,
                'delivered_qty'           => $deliveredQty,
                'remaining_qty'           => $remainingQty,
                'status'                  => $statusEnum->value,
                'status_label'            => $statusEnum->label(),
                'unit_price'              => $unitPrice,
                'specifications_note'     => $specNote,
                'service_fee_per_unit'    => $feePerUnit,
                'remaining_product_value' => $remainingProductValue,
                'remaining_service_fee'   => $remainingServiceFee,
                'total_service_fee'       => $itemTotalServiceFee,
            ];
        })->values()->all();

        $orderServiceFee = $order && (float) $order->service_fee > 0
            ? round((float) $order->service_fee, 2)
            : round($totalItemsServiceFee, 2);

        $orderTotal = $order ? round((float) $order->total_amount, 2) : 0.0;
        $orderPaid = $order ? round((float) $order->paid_amount, 2) : 0.0;

        return [
            'customer' => $customer ? [
                'id'      => (int) $customer->id,
                'name'    => (string) $customer->name,
                'phone'   => (string) ($customer->phone ?? ''),
                'address' => (string) ($customer->address ?? ''),
            ] : null,
            'order' => $order ? [
                'id'                   => (int) $order->id,
                'order_code'           => (string) $order->order_code,
                'order_type'           => (string) $order->order_type,
                'payment_method'       => (string) ($order->payment_method ?: 'bank_transfer'),
                'shipping_method'      => (string) ($order->shipping_method ?: 'freight'),
                'shipping_method_id'   => $order->shipping_method_id ? (int) $order->shipping_method_id : null,
                'shipping_driver_id'   => $order->shipping_driver_id ? (int) $order->shipping_driver_id : null,
                'driver_name'          => $order->driver_name,
                'driver_phone'         => $order->driver_phone,
                'driver_vehicle_plate' => $order->driver_vehicle_plate,
                'shipping_fee'         => round((float) $order->shipping_fee, 2),
                'service_fee'          => $orderServiceFee,
                'total_amount'         => $orderTotal,
                'paid_amount'          => $orderPaid,
                'remaining_amount'     => round(max(0.0, $orderTotal - $orderPaid), 2),
                'payment_status'       => (string) $order->payment_status,
            ] : null,
            'items'             => $items,
            'dispatch_receipts' => $this->resolveDispatchReceipts($order?->id ? (int) $order->id : null, $items),
            'summary'           => [
                'total_remaining_qty'           => $totalRemainingQty,
                'total_remaining_product_value' => round($totalRemainingProductValue, 2),
                'total_service_fee'             => $orderServiceFee,
            ],
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp từng đợt xuất hàng kèm chi tiết tiền hàng/DV/ship và trạng thái phiếu thu.
     * =====================================================================
     *
     * INPUT: ?int $orderId, array<int, array<string, mixed>> $stockItems.
     * OUTPUT: list<array<string, mixed>>.
     * SIDE EFFECT: Chỉ đọc DB (`shipments`, `shipment_items`, `payments`, `users`).
     * =====================================================================
     */
    private function resolveDispatchReceipts(?int $orderId, array $stockItems): array
    {
        if (! Schema::hasTable('shipments') || ! Schema::hasTable('shipment_items')) {
            return [];
        }

        $byStockId = [];
        $byOrderItemId = [];
        $stockIds = [];

        foreach ($stockItems as $row) {
            $sid = (int) ($row['id'] ?? 0);
            $oid = (int) ($row['order_item_id'] ?? 0);
            if ($sid > 0) {
                $stockIds[] = $sid;
                $byStockId[$sid] = $row;
            }
            if ($oid > 0) {
                $byOrderItemId[$oid] = $row;
            }
        }

        if ($orderId === null && $stockIds === []) {
            return [];
        }

        $shipments = DB::table('shipments')
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->where(function ($query) use ($orderId, $stockIds): void {
                if ($orderId !== null) {
                    $query->where('order_id', $orderId);
                }
                if ($stockIds !== []) {
                    $method = $orderId !== null ? 'orWhereIn' : 'whereIn';
                    $query->{$method}('id', function ($sub) use ($stockIds): void {
                        $sub->select('shipment_id')
                            ->from('shipment_items')
                            ->whereIn('customer_stock_id', $stockIds);
                    });
                }
            })
            ->orderBy('id')
            ->get([
                'id',
                'shipment_code',
                'order_id',
                'shipping_method',
                'carrier_name',
                'tracking_code',
                'shipping_fee',
                'status',
                'dispatched_at',
                'created_by',
                'created_at',
            ]);

        if ($shipments->isEmpty()) {
            return [];
        }

        $shipmentIds = $shipments->pluck('id')->map(fn ($id): int => (int) $id)->all();

        $rawItems = DB::table('shipment_items')
            ->whereIn('shipment_id', $shipmentIds)
            ->orderBy('id')
            ->get([
                'id',
                'shipment_id',
                'customer_stock_id',
                'order_item_id',
                'product_name',
                'variant_name',
                'sku',
                'unit',
                'quantity',
            ])
            ->groupBy('shipment_id');

        $paymentsByShipment = $this->loadPaymentsByShipment($shipmentIds);
        $userNames = $this->resolveActorNames($shipments, $paymentsByShipment);

        $rows = [];
        foreach ($shipments as $index => $shipment) {
            $sid = (int) $shipment->id;
            $shipItems = $rawItems->get($sid, collect());
            $payment = $paymentsByShipment->get($sid)?->first();
            $mapped = $this->mapShipmentLineItems($shipItems, $byStockId, $byOrderItemId);

            $shippingFee = round(max(0.0, (float) $shipment->shipping_fee), 2);
            $computedTotal = round($mapped['product_amount'] + $mapped['service_fee'] + $shippingFee, 2);
            $amount = $payment ? round((float) $payment->amount, 2) : $computedTotal;

            $isConfirmed = $payment !== null && (string) $payment->status === 'confirmed';
            $collectorId = $isConfirmed ? ($payment->confirmed_by ?? $payment->created_by) : null;
            $rawCollectedAt = $isConfirmed ? ($payment->paid_at ?? $payment->created_at) : null;
            $rawDispatchedAt = $shipment->dispatched_at ?? $shipment->created_at;

            $rows[] = [
                'stt'               => $index + 1,
                'shipment_id'       => $sid,
                'shipment_code'     => (string) $shipment->shipment_code,
                'shipment_status'   => (string) $shipment->status,
                'payment_id'        => $payment ? (int) $payment->id : null,
                'payment_code'      => $payment ? (string) $payment->payment_code : null,
                'payment_status'    => $payment ? (string) $payment->status : 'unpaid',
                'payment_method'    => $payment ? (string) $payment->method : null,
                'product_summary'   => $mapped['product_summary'],
                'sku_summary'       => $mapped['sku_summary'],
                'total_quantity'    => $mapped['total_quantity'],
                'dispatched_at'     => $rawDispatchedAt ? Carbon::parse((string) $rawDispatchedAt)->toIso8601String() : null,
                'dispatcher_name'   => $shipment->created_by ? ($userNames[(int) $shipment->created_by] ?? null) : null,
                'collected_at'      => $rawCollectedAt ? Carbon::parse((string) $rawCollectedAt)->toIso8601String() : null,
                'collector_name'    => $collectorId ? ($userNames[(int) $collectorId] ?? null) : null,
                'product_amount'    => $mapped['product_amount'],
                'service_fee'       => $mapped['service_fee'],
                'discount_amount'   => 0.0,
                'adjustment_amount' => 0.0,
                'shipping_fee'      => $shippingFee,
                'total_amount'      => $amount,
                'items'             => $mapped['items'],
            ];
        }

        return $rows;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp phiếu thu còn hiệu lực theo danh sách `shipment_id`.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: Collection<int, Collection<int, object>>.
     * SIDE EFFECT: Chỉ đọc bảng `payments`.
     * =====================================================================
     */
    private function loadPaymentsByShipment(array $shipmentIds): Collection
    {
        if (! Schema::hasTable('payments')) {
            return collect();
        }

        return DB::table('payments')
            ->whereIn('shipment_id', $shipmentIds)
            ->whereNull('deleted_at')
            ->where('status', '!=', 'cancelled')
            ->orderByDesc('id')
            ->get([
                'id',
                'payment_code',
                'shipment_id',
                'method',
                'amount',
                'status',
                'paid_at',
                'created_by',
                'confirmed_by',
                'created_at',
            ])
            ->groupBy('shipment_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu tên người xuất/người thu một lượt để tránh N+1.
     * =====================================================================
     *
     * INPUT: Collection $shipments, Collection $paymentsByShipment.
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Chỉ đọc bảng `users`.
     * =====================================================================
     */
    private function resolveActorNames(Collection $shipments, Collection $paymentsByShipment): array
    {
        $userIds = $shipments->pluck('created_by')
            ->merge($paymentsByShipment->flatten(1)->pluck('created_by'))
            ->merge($paymentsByShipment->flatten(1)->pluck('confirmed_by'))
            ->filter()
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($userIds === [] || ! Schema::hasTable('users')) {
            return [];
        }

        return DB::table('users')->whereIn('id', $userIds)->pluck('name', 'id')->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quy đổi các dòng hàng trong một phiếu giao sang tiền sản phẩm, tiền dịch vụ và mô tả gọn.
     * =====================================================================
     *
     * INPUT: Collection $shipItems, array $byStockId, array $byOrderItemId.
     * OUTPUT: array{items: list<array>, total_quantity: int, product_amount: float, service_fee: float, product_summary: string, sku_summary: string}.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function mapShipmentLineItems(Collection $shipItems, array $byStockId, array $byOrderItemId): array
    {
        $productAmount = 0.0;
        $serviceFee = 0.0;
        $totalQty = 0;
        $lineItems = [];

        foreach ($shipItems as $item) {
            $qty = max(0, (int) $item->quantity);
            $totalQty += $qty;

            $meta = ($item->customer_stock_id ? ($byStockId[(int) $item->customer_stock_id] ?? null) : null)
                ?? ($item->order_item_id ? ($byOrderItemId[(int) $item->order_item_id] ?? null) : null);

            $unitPrice = max(0.0, (float) ($meta['unit_price'] ?? 0));
            $feePerUnit = max(0.0, (float) ($meta['service_fee_per_unit'] ?? 0));

            $productAmount += $qty * $unitPrice;
            $serviceFee += $qty * $feePerUnit;

            $lineItems[] = [
                'product_name' => (string) $item->product_name,
                'variant_name' => $item->variant_name,
                'sku'          => $item->sku,
                'unit'         => (string) ($item->unit ?: 'cái'),
                'quantity'     => $qty,
                'unit_price'   => $unitPrice,
            ];
        }

        $firstItem = $lineItems[0] ?? null;
        $extraCount = max(0, count($lineItems) - 1);

        return [
            'items'           => $lineItems,
            'total_quantity'  => $totalQty,
            'product_amount'  => round($productAmount, 2),
            'service_fee'     => round($serviceFee, 2),
            'product_summary' => $firstItem
                ? trim((string) $firstItem['product_name']) . ($extraCount > 0 ? " (+{$extraCount} SP)" : '')
                : '—',
            'sku_summary'     => $shipItems->pluck('sku')->filter()->unique()->implode(', ') ?: '—',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa chuỗi rỗng về null.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
