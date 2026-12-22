<?php

namespace Modules\Inventory\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryMovement;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối nghiệp vụ Tồn kho xưởng (`Inventory`).
 * =====================================================================
 *
 * Là cổng duy nhất được phép thay đổi số lượng tồn kho (`on_hand_qty`,
 * `reserved_qty`, `available_qty`), ghi sổ cái bất biến `inventory_movements`
 * và đồng bộ ngược tồn khả dụng về `products.stock_qty` / `product_variants.stock_qty`.
 * =====================================================================
 */
class InventoryService
{
    public function __construct(
        private readonly InventoryLookupService $lookupService,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        return $this->lookupService->options();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $pagination
     */
    public function paginate(array $filters, array $pagination): LengthAwarePaginator
    {
        return $this->lookupService->paginate($filters, $pagination);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $pagination
     */
    public function paginateProducts(array $filters, array $pagination): LengthAwarePaginator
    {
        return $this->lookupService->paginateProducts($filters, $pagination);
    }

    /**
     * @return array<string, mixed>
     */
    public function productDetail(Product $product, ?string $dateFrom = null, ?string $dateTo = null): array
    {
        return $this->lookupService->productDetail($product, $dateFrom, $dateTo);
    }

    /**
     * @return array<string, int>
     */
    public function summaryCounts(?int $productId = null): array
    {
        return $this->lookupService->summaryCounts($productId);
    }

    /**
     * @return array<string, int>
     */
    public function productSummaryCounts(): array
    {
        return $this->lookupService->productSummaryCounts();
    }

    public function paginateMovements(
        InventoryItem $item,
        int $perPage = 20,
        int $page = 1,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): LengthAwarePaginator {
        return $this->lookupService->paginateMovements($item, $perPage, $page, $dateFrom, $dateTo);
    }

    public function paginateReservations(InventoryItem $item, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        return $this->lookupService->paginateReservations($item, $perPage, $page);
    }

    /**
     * Nhập thêm hàng vào kho thực tế (`on_hand_qty += quantity`).
     */
    public function importStock(InventoryItem $item, int $quantity, ?string $note = null, ?int $userId = null): InventoryItem
    {
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => ['Số lượng nhập kho phải lớn hơn 0.']]);
        }

        return DB::transaction(function () use ($item, $quantity, $note, $userId): InventoryItem {
            /** @var InventoryItem $locked */
            $locked = InventoryItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $newOnHand = (int) $locked->on_hand_qty + $quantity;
            $newReserved = (int) $locked->reserved_qty;
            $newAvailable = $newOnHand - $newReserved;

            $locked->update([
                'on_hand_qty'   => $newOnHand,
                'available_qty' => $newAvailable,
                'updated_by'    => $userId,
            ]);

            $this->recordMovement(
                item: $locked,
                type: InventoryMovementType::StockIn,
                qtyDelta: $quantity,
                referenceType: 'manual_import',
                referenceId: $userId,
                note: $this->nullableTrim($note) ?? "Nhập kho {$quantity} {$locked->unit}",
                userId: $userId,
            );

            $this->syncCatalogStockQty($locked);

            return $locked->fresh();
        });
    }

    /**
     * Nhập kho hàng loạt nhiều SKU trong cùng 1 transaction (khóa dòng theo `id ASC` tránh deadlock).
     *
     * @param  array<int, array{inventory_item_id: int, quantity: int}>  $entries
     * @return array{items: list<InventoryItem>, imported_count: int, total_quantity: int}
     */
    public function bulkImportStock(array $entries, ?string $note = null, ?int $userId = null): array
    {
        if ($entries === []) {
            throw ValidationException::withMessages([
                'items' => ['Vui lòng chọn ít nhất 1 SKU để nhập kho.'],
            ]);
        }

        $qtyById = [];
        foreach ($entries as $idx => $entry) {
            $itemId = (int) ($entry['inventory_item_id'] ?? 0);
            $qty = (int) ($entry['quantity'] ?? 0);

            if ($itemId <= 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.inventory_item_id" => ['SKU không hợp lệ.'],
                ]);
            }

            if (isset($qtyById[$itemId])) {
                throw ValidationException::withMessages([
                    "items.{$idx}.inventory_item_id" => ['Không được chọn trùng SKU trong cùng đợt nhập kho.'],
                ]);
            }

            if ($qty <= 0) {
                throw ValidationException::withMessages([
                    "items.{$idx}.quantity" => ['Số lượng nhập kho phải lớn hơn 0.'],
                ]);
            }

            $qtyById[$itemId] = $qty;
        }

        ksort($qtyById);
        $cleanNote = $this->nullableTrim($note);

        return DB::transaction(function () use ($qtyById, $cleanNote, $userId): array {
            $ids = array_keys($qtyById);
            $lockedItems = InventoryItem::query()
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($lockedItems->count() !== count($ids)) {
                throw ValidationException::withMessages([
                    'items' => ['Một hoặc nhiều SKU không tồn tại trong hệ thống tồn kho.'],
                ]);
            }

            $updatedItems = [];
            $totalQuantity = 0;

            foreach ($qtyById as $itemId => $quantity) {
                /** @var InventoryItem $locked */
                $locked = $lockedItems->get($itemId);

                $newOnHand = (int) $locked->on_hand_qty + $quantity;
                $newAvailable = $newOnHand - (int) $locked->reserved_qty;

                $locked->update([
                    'on_hand_qty'   => $newOnHand,
                    'available_qty' => $newAvailable,
                    'updated_by'    => $userId,
                ]);

                $this->recordMovement(
                    item: $locked,
                    type: InventoryMovementType::StockIn,
                    qtyDelta: $quantity,
                    referenceType: 'manual_bulk_import',
                    referenceId: $userId,
                    note: $cleanNote ?? "Nhập kho hàng loạt {$quantity} {$locked->unit}",
                    userId: $userId,
                );

                $this->syncCatalogStockQty($locked);
                $updatedItems[] = $locked->fresh();
                $totalQuantity += $quantity;
            }

            return [
                'items'          => $updatedItems,
                'imported_count' => count($updatedItems),
                'total_quantity' => $totalQuantity,
            ];
        });
    }

    /**
     * Xuất kho thủ công (hàng hỏng, tiêu hao, xuất nội bộ): `on_hand_qty -= quantity`.
     */
    public function exportStock(InventoryItem $item, int $quantity, ?string $note = null, ?int $userId = null): InventoryItem
    {
        if ($quantity <= 0) {
            throw ValidationException::withMessages(['quantity' => ['Số lượng xuất kho phải lớn hơn 0.']]);
        }

        return DB::transaction(function () use ($item, $quantity, $note, $userId): InventoryItem {
            /** @var InventoryItem $locked */
            $locked = InventoryItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if ($quantity > (int) $locked->available_qty) {
                throw ValidationException::withMessages([
                    'quantity' => ["Chỉ còn {$locked->available_qty} {$locked->unit} khả dụng (đang giữ chỗ {$locked->reserved_qty}), không thể xuất {$quantity}."],
                ]);
            }

            $newOnHand = (int) $locked->on_hand_qty - $quantity;
            $newAvailable = $newOnHand - (int) $locked->reserved_qty;

            $locked->update([
                'on_hand_qty'   => $newOnHand,
                'available_qty' => $newAvailable,
                'updated_by'    => $userId,
            ]);

            $this->recordMovement(
                item: $locked,
                type: InventoryMovementType::StockOut,
                qtyDelta: -$quantity,
                referenceType: 'manual_export',
                referenceId: $userId,
                note: $this->nullableTrim($note) ?? "Xuất kho {$quantity} {$locked->unit}",
                userId: $userId,
            );

            $this->syncCatalogStockQty($locked);

            return $locked->fresh();
        });
    }

    /**
     * Kiểm kê đặt lại số tồn thực tế (`on_hand_qty`), không được thấp hơn lượng đang giữ cho đơn (`reserved_qty`).
     */
    public function adjustStock(InventoryItem $item, int $targetOnHandQty, string $note, ?int $userId = null): InventoryItem
    {
        $cleanNote = trim($note);
        if ($cleanNote === '') {
            throw ValidationException::withMessages(['note' => ['Vui lòng nhập lý do kiểm kê điều chỉnh.']]);
        }

        return DB::transaction(function () use ($item, $targetOnHandQty, $cleanNote, $userId): InventoryItem {
            /** @var InventoryItem $locked */
            $locked = InventoryItem::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            $reserved = (int) $locked->reserved_qty;
            if ($targetOnHandQty < $reserved) {
                throw ValidationException::withMessages([
                    'on_hand_qty' => ["Tồn thực tế kiểm kê ({$targetOnHandQty}) không thể nhỏ hơn số lượng đang giữ chỗ cho đơn hàng ({$reserved})."],
                ]);
            }

            $delta = $targetOnHandQty - (int) $locked->on_hand_qty;
            if ($delta === 0) {
                throw ValidationException::withMessages([
                    'on_hand_qty' => ['Số lượng kiểm kê mới trùng với tồn thực tế hiện tại.'],
                ]);
            }

            $newAvailable = $targetOnHandQty - $reserved;

            $locked->update([
                'on_hand_qty'   => $targetOnHandQty,
                'available_qty' => $newAvailable,
                'updated_by'    => $userId,
            ]);

            $this->recordMovement(
                item: $locked,
                type: InventoryMovementType::Adjustment,
                qtyDelta: $delta,
                referenceType: 'manual_adjustment',
                referenceId: $userId,
                note: $cleanNote,
                userId: $userId,
            );

            $this->syncCatalogStockQty($locked);

            return $locked->fresh();
        });
    }

    /**
     * Cập nhật ngưỡng cảnh báo sắp hết hàng (`low_stock_threshold`).
     */
    public function updateThreshold(InventoryItem $item, int $threshold, ?int $userId = null): InventoryItem
    {
        $item->update([
            'low_stock_threshold' => max(0, $threshold),
            'updated_by'          => $userId,
        ]);

        return $item->fresh();
    }

    /**
     * Ghi 1 dòng sổ cái biến động và đồng bộ số tồn khả dụng về Product / ProductVariant.
     */
    public function recordMovement(
        InventoryItem $item,
        InventoryMovementType $type,
        int $qtyDelta,
        ?string $referenceType,
        ?int $referenceId,
        ?string $note,
        ?int $userId,
    ): InventoryMovement {
        return InventoryMovement::query()->create([
            'inventory_item_id' => $item->id,
            'type'              => $type->value,
            'qty_delta'         => $qtyDelta,
            'on_hand_after'     => (int) $item->on_hand_qty,
            'reserved_after'    => (int) $item->reserved_qty,
            'available_after'   => (int) $item->available_qty,
            'reference_type'    => $referenceType,
            'reference_id'      => $referenceId,
            'note'              => $this->nullableTrim($note),
            'created_by'        => $userId,
            'created_at'        => now(),
        ]);
    }

    /**
     * Đồng bộ số lượng khả dụng (`available_qty`) ngược về cột `stock_qty` trên Product / ProductVariant.
     */
    public function syncCatalogStockQty(InventoryItem $item): void
    {
        $syncedQty = max(0, (int) $item->available_qty);

        if ($item->product_variant_id !== null && class_exists(ProductVariant::class)) {
            ProductVariant::query()
                ->whereKey($item->product_variant_id)
                ->update(['stock_qty' => $syncedQty]);

            return;
        }

        if (class_exists(Product::class)) {
            Product::query()
                ->whereKey($item->product_id)
                ->update(['stock_qty' => $syncedQty]);
        }
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
