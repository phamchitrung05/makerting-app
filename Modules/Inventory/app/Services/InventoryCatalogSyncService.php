<?php

namespace Modules\Inventory\Services;

use Modules\Core\Contracts\InventoryCatalogSyncContract;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Đồng bộ tự động danh mục `Product` / `ProductVariant` sang `Inventory`.
 * =====================================================================
 *
 * Implement `InventoryCatalogSyncContract` để khi `ProductService` tạo mới
 * sản phẩm hoặc thêm mới biến thể SKU, module `Inventory` tự động khởi tạo
 * bản ghi theo dõi tồn kho kèm bút toán `opening_stock`.
 * =====================================================================
 */
class InventoryCatalogSyncService implements InventoryCatalogSyncContract
{
    public function __construct(
        private readonly InventoryService $inventoryService,
    ) {}

    public function syncProduct(int $productId, array $newVariantIds = [], ?int $userId = null): void
    {
        /** @var Product|null $product */
        $product = Product::query()
            ->with(['variants' => static fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->find($productId);

        if ($product === null) {
            return;
        }

        $hasProductSku = $product->sku !== null && trim((string) $product->sku) !== '';
        $hasVariants = (bool) $product->has_variants && $product->variants->isNotEmpty();

        if (! $hasVariants || $hasProductSku) {
            $this->ensureTrackedRow(
                productId: (int) $product->id,
                variantId: null,
                sku: $product->sku,
                productName: (string) $product->name,
                variantName: null,
                unit: (string) ($product->unit ?: 'cái'),
                initialQty: max(0, (int) ($product->stock_qty ?? 0)),
                userId: $userId,
            );
        }

        foreach ($product->variants as $variant) {
            /** @var ProductVariant $variant */
            $this->ensureTrackedRow(
                productId: (int) $product->id,
                variantId: (int) $variant->id,
                sku: $variant->sku,
                productName: (string) $product->name,
                variantName: (string) $variant->name,
                unit: (string) ($variant->unit ?: ($product->unit ?: 'cái')),
                initialQty: max(0, (int) ($variant->stock_qty ?? 0)),
                userId: $userId,
            );
        }
    }

    public function deleteVariants(array $variantIds): void
    {
        if ($variantIds === []) {
            return;
        }

        InventoryItem::query()
            ->whereIn('product_variant_id', array_map('intval', $variantIds))
            ->delete();
    }

    public function deleteByProduct(int $productId): void
    {
        InventoryItem::query()
            ->where('product_id', $productId)
            ->delete();
    }

    /**
     * Tạo mới bản ghi `inventory_items` nếu chưa có (kèm bút toán `opening_stock` nếu > 0),
     * hoặc chỉ cập nhật tên/SKU/đơn vị nếu bản ghi tồn kho đã tồn tại.
     */
    public function ensureTrackedRow(
        int $productId,
        ?int $variantId,
        ?string $sku,
        string $productName,
        ?string $variantName,
        string $unit,
        int $initialQty,
        ?int $userId = null,
    ): InventoryItem {
        $itemKey = InventoryItem::makeItemKey($productId, $variantId);

        /** @var InventoryItem|null $existing */
        $existing = InventoryItem::withTrashed()
            ->where('item_key', $itemKey)
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            if ($existing->trashed()) {
                $existing->restore();
            }

            $existing->update([
                'sku'          => $sku,
                'product_name' => $productName,
                'variant_name' => $variantName,
                'unit'         => $unit ?: 'cái',
                'updated_by'   => $userId,
            ]);

            return $existing;
        }

        $safeInitial = max(0, $initialQty);

        /** @var InventoryItem $created */
        $created = InventoryItem::query()->create([
            'item_key'            => $itemKey,
            'product_id'          => $productId,
            'product_variant_id'  => $variantId,
            'sku'                 => $sku,
            'product_name'        => $productName,
            'variant_name'        => $variantName,
            'unit'                => $unit ?: 'cái',
            'on_hand_qty'         => $safeInitial,
            'reserved_qty'        => 0,
            'available_qty'       => $safeInitial,
            'low_stock_threshold' => (int) config('inventory.default_low_threshold', 10),
            'created_by'          => $userId,
            'updated_by'          => $userId,
        ]);

        if ($safeInitial > 0) {
            $this->inventoryService->recordMovement(
                item: $created,
                type: InventoryMovementType::OpeningStock,
                qtyDelta: $safeInitial,
                referenceType: 'product',
                referenceId: $productId,
                note: "Khởi tạo tồn đầu kỳ {$safeInitial} {$created->unit} khi thêm mới",
                userId: $userId,
            );
        }

        return $created;
    }
}
