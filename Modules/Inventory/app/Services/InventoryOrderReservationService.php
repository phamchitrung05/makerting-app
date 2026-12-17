<?php

namespace Modules\Inventory\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\OrderInventoryReservation;
use Modules\Order\Contracts\InventoryOrderReservationContract;
use Modules\Order\Models\Order;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Xử lý giữ chỗ (`reserve`), nhả giữ chỗ (`release`) và
 * xuất trừ thực tế (`deduct`) khi tạo, sửa, hoàn thành hoặc hủy `Order`.
 * =====================================================================
 */
class InventoryOrderReservationService implements InventoryOrderReservationContract
{
    public function __construct(
        private readonly InventoryService $inventoryService,
        private readonly InventoryCatalogSyncService $catalogSyncService,
    ) {}

    public function syncReservation(int $orderId, ?int $userId = null): void
    {
        DB::transaction(function () use ($orderId, $userId): void {
            /** @var Order|null $order */
            $order = Order::query()->with('items')->find($orderId);
            if ($order === null) {
                return;
            }

            $desiredByItemId = $this->resolveDesiredQtyByInventoryItem($order, $userId);
            $existingRows = OrderInventoryReservation::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->get()
                ->keyBy('inventory_item_id');

            $allItemIds = array_values(array_unique(array_merge(
                array_keys($desiredByItemId),
                $existingRows->keys()->map(fn ($id): int => (int) $id)->all(),
            )));
            sort($allItemIds);

            foreach ($allItemIds as $itemId) {
                $targetQty = (int) ($desiredByItemId[$itemId] ?? 0);
                /** @var OrderInventoryReservation|null $resRow */
                $resRow = $existingRows->get($itemId);
                $currentReserved = $resRow ? (int) $resRow->reserved_qty : 0;
                $delta = $targetQty - $currentReserved;

                if ($delta === 0) {
                    continue;
                }

                /** @var InventoryItem $item */
                $item = InventoryItem::query()->whereKey($itemId)->lockForUpdate()->firstOrFail();

                if ($delta > 0 && $delta > (int) $item->available_qty) {
                    $maxAllowed = $currentReserved + (int) $item->available_qty;
                    throw ValidationException::withMessages([
                        'items' => ["Sản phẩm \"{$item->product_name}\" chỉ còn tối đa {$maxAllowed} {$item->unit} khả dụng trong kho để giữ chỗ."],
                    ]);
                }

                $newReserved = max(0, (int) $item->reserved_qty + $delta);
                $newAvailable = (int) $item->on_hand_qty - $newReserved;

                $item->update([
                    'reserved_qty'  => $newReserved,
                    'available_qty' => $newAvailable,
                    'updated_by'    => $userId,
                ]);

                if ($targetQty <= 0) {
                    $resRow?->delete();
                } else {
                    OrderInventoryReservation::query()->updateOrCreate(
                        ['order_id' => $orderId, 'inventory_item_id' => $itemId],
                        ['reserved_qty' => $targetQty],
                    );
                }

                $this->inventoryService->recordMovement(
                    item: $item,
                    type: $delta > 0 ? InventoryMovementType::OrderReserve : InventoryMovementType::OrderRelease,
                    qtyDelta: -$delta,
                    referenceType: 'order',
                    referenceId: $orderId,
                    note: $delta > 0
                        ? "Giữ chỗ {$delta} {$item->unit} cho đơn {$order->order_code}"
                        : 'Nhả giữ chỗ ' . abs($delta) . " {$item->unit} từ đơn {$order->order_code}",
                    userId: $userId,
                );

                $this->inventoryService->syncCatalogStockQty($item);
            }
        });
    }

    public function completeReservation(int $orderId, ?int $userId = null): void
    {
        DB::transaction(function () use ($orderId, $userId): void {
            /** @var Order|null $order */
            $order = Order::query()->with('items')->find($orderId);
            if ($order === null) {
                return;
            }

            $desiredByItemId = $this->resolveDesiredQtyByInventoryItem($order, $userId);
            $existingRows = OrderInventoryReservation::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->get()
                ->keyBy('inventory_item_id');

            $allItemIds = array_values(array_unique(array_merge(
                array_keys($desiredByItemId),
                $existingRows->keys()->map(fn ($id): int => (int) $id)->all(),
            )));
            sort($allItemIds);

            foreach ($allItemIds as $itemId) {
                $deductQty = (int) ($desiredByItemId[$itemId] ?? 0);
                /** @var OrderInventoryReservation|null $resRow */
                $resRow = $existingRows->get($itemId);
                $wasReserved = $resRow ? (int) $resRow->reserved_qty : 0;

                if ($deductQty <= 0 && $wasReserved <= 0) {
                    continue;
                }

                /** @var InventoryItem $item */
                $item = InventoryItem::query()->whereKey($itemId)->lockForUpdate()->firstOrFail();

                $extraNeeded = $deductQty - $wasReserved;
                if ($extraNeeded > 0 && $extraNeeded > (int) $item->available_qty) {
                    $maxAllowed = $wasReserved + (int) $item->available_qty;
                    throw ValidationException::withMessages([
                        'items' => ["Sản phẩm \"{$item->product_name}\" chỉ còn tối đa {$maxAllowed} {$item->unit} trong kho để hoàn thành đơn."],
                    ]);
                }

                if ($deductQty > (int) $item->on_hand_qty) {
                    throw ValidationException::withMessages([
                        'items' => ["Tồn thực tế của \"{$item->product_name}\" ({$item->on_hand_qty}) không đủ để xuất bán {$deductQty} {$item->unit}."],
                    ]);
                }

                $newOnHand = max(0, (int) $item->on_hand_qty - $deductQty);
                $newReserved = max(0, (int) $item->reserved_qty - $wasReserved);
                $newAvailable = $newOnHand - $newReserved;

                $item->update([
                    'on_hand_qty'   => $newOnHand,
                    'reserved_qty'  => $newReserved,
                    'available_qty' => $newAvailable,
                    'updated_by'    => $userId,
                ]);

                $resRow?->delete();

                $this->inventoryService->recordMovement(
                    item: $item,
                    type: InventoryMovementType::OrderDeduct,
                    qtyDelta: -$deductQty,
                    referenceType: 'order',
                    referenceId: $orderId,
                    note: "Trừ kho thực tế {$deductQty} {$item->unit} khi hoàn thành đơn {$order->order_code}",
                    userId: $userId,
                );

                $this->inventoryService->syncCatalogStockQty($item);
            }
        });
    }

    public function releaseReservation(int $orderId, ?int $userId = null): void
    {
        DB::transaction(function () use ($orderId, $userId): void {
            $order = Order::withTrashed()->find($orderId);
            $orderCode = $order?->order_code ?: "#{$orderId}";

            $existingRows = OrderInventoryReservation::query()
                ->where('order_id', $orderId)
                ->lockForUpdate()
                ->get();

            foreach ($existingRows as $resRow) {
                $releaseQty = (int) $resRow->reserved_qty;
                if ($releaseQty > 0) {
                    /** @var InventoryItem|null $item */
                    $item = InventoryItem::query()->whereKey($resRow->inventory_item_id)->lockForUpdate()->first();
                    if ($item !== null) {
                        $newReserved = max(0, (int) $item->reserved_qty - $releaseQty);
                        $newAvailable = (int) $item->on_hand_qty - $newReserved;

                        $item->update([
                            'reserved_qty'  => $newReserved,
                            'available_qty' => $newAvailable,
                            'updated_by'    => $userId,
                        ]);

                        $this->inventoryService->recordMovement(
                            item: $item,
                            type: InventoryMovementType::OrderRelease,
                            qtyDelta: $releaseQty,
                            referenceType: 'order',
                            referenceId: $orderId,
                            note: "Hoàn giữ chỗ {$releaseQty} {$item->unit} do hủy/xóa đơn {$orderCode}",
                            userId: $userId,
                        );

                        $this->inventoryService->syncCatalogStockQty($item);
                    }
                }

                $resRow->delete();
            }
        });
    }

    /**
     * Quy đổi các dòng sản phẩm của `Order` sang map `[inventory_item_id => tổng SL]`.
     *
     * @return array<int, int>
     */
    private function resolveDesiredQtyByInventoryItem(Order $order, ?int $userId = null): array
    {
        $desired = [];

        foreach ($order->items as $orderItem) {
            if (! $orderItem->product_id) {
                continue;
            }

            $qty = max(1, (int) $orderItem->quantity);
            $productId = (int) $orderItem->product_id;
            $variantId = $orderItem->product_variant_id ? (int) $orderItem->product_variant_id : null;

            $item = $this->findOrBootstrapItem($productId, $variantId, $userId);
            if ($item === null) {
                continue;
            }

            $desired[(int) $item->id] = ($desired[(int) $item->id] ?? 0) + $qty;
        }

        return $desired;
    }

    private function findOrBootstrapItem(int $productId, ?int $variantId, ?int $userId): ?InventoryItem
    {
        $itemKey = InventoryItem::makeItemKey($productId, $variantId);
        $existing = InventoryItem::withTrashed()->where('item_key', $itemKey)->first();
        if ($existing !== null) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            return $existing;
        }

        /** @var Product|null $product */
        $product = Product::query()->find($productId);
        if ($product === null) {
            return null;
        }

        /** @var ProductVariant|null $variant */
        $variant = $variantId !== null ? ProductVariant::query()->find($variantId) : null;
        $initialQty = $variant !== null
            ? max(0, (int) ($variant->stock_qty ?? 0))
            : max(0, (int) ($product->stock_qty ?? 0));

        return $this->catalogSyncService->ensureTrackedRow(
            productId: (int) $product->id,
            variantId: $variant?->id ? (int) $variant->id : null,
            sku: $variant?->sku ?? $product->sku,
            productName: (string) $product->name,
            variantName: $variant?->name,
            unit: (string) ($variant?->unit ?: ($product->unit ?: 'cái')),
            initialQty: $initialQty,
            userId: $userId,
        );
    }
}
