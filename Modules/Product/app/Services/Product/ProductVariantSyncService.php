<?php

namespace Modules\Product\Services\Product;

use Modules\Product\Models\Product;
use Modules\Product\Models\ProductPriceTier;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service đồng bộ danh sách biến thể (`product_variants`).
 * =====================================================================
 *
 * Tách từ `ProductService` vào thư mục con `Services/Product/` theo chuẩn
 * Service `< 450` dòng. Phụ trách xóa biến thể bị gỡ bỏ, tránh đụng UNIQUE
 * SKU khi hoán đổi giữa các biến thể cùng sản phẩm, gán duy nhất 1 biến thể
 * mặc định và bảo vệ `stock_qty` của biến thể đã tạo.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - sync(Product $product, array $rows): đồng bộ toàn bộ biến thể và trả danh sách ID thêm/xóa.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Product` và mảng `$rows` đã validate.
 * - OUTPUT: `array{created_variant_ids: array<int, int>, deleted_variant_ids: array<int, int>}`.
 * =====================================================================
 */
class ProductVariantSyncService
{
    public function __construct(
        private readonly ProductAttributeNormalizer $normalizer = new ProductAttributeNormalizer(),
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ danh sách biến thể (`product_variants`) của sản phẩm.
     * =====================================================================
     *
     * INPUT: Product $product, array<int, array<string, mixed>> $rows.
     * OUTPUT: array{created_variant_ids: array<int, int>, deleted_variant_ids: array<int, int>}.
     * SIDE EFFECT: xóa biến thể không còn trong mảng, cập nhật hoặc tạo mới theo thứ tự `sort_order`.
     * =====================================================================
     */
    public function sync(Product $product, array $rows): array
    {
        $existingIds = $product->variants()->pluck('id')->all();

        $keptIds = [];
        foreach ($rows as $row) {
            $id = isset($row['id']) ? (int) $row['id'] : 0;
            if ($id > 0 && in_array($id, $existingIds, true)) {
                $keptIds[] = $id;
            }
        }

        $deletedVariantIds = array_values(array_map('intval', array_diff($existingIds, $keptIds)));

        // Xóa trước các biến thể bị gỡ bỏ (giải phóng SKU cũ trước khi cập nhật/thêm mới).
        if ($keptIds === []) {
            $product->variants()->delete();
        } else {
            $product->variants()->whereNotIn('id', $keptIds)->delete();
        }

        // Bảo đảm có duy nhất 1 biến thể mặc định nếu sản phẩm có biến thể.
        $hasExplicitDefault = false;
        foreach ($rows as $row) {
            if (! empty($row['is_default'])) {
                $hasExplicitDefault = true;
                break;
            }
        }

        // Tạm xóa SKU trên các dòng giữ lại để tránh đụng UNIQUE khi hoán đổi SKU giữa 2 biến thể cùng sản phẩm.
        if ($keptIds !== []) {
            ProductVariant::query()
                ->where('product_id', $product->id)
                ->whereIn('id', $keptIds)
                ->update(['sku' => null]);
        }

        // Nạp lại map sau khi tạm xóa SKU để Eloquent nhận diện `sku` là dirty và ghi lại đầy đủ vào DB.
        $existingMap = $product->variants()->get()->keyBy('id');

        $defaultAssigned = false;
        $createdVariantIds = [];
        foreach (array_values($rows) as $index => $row) {
            $isDefault = $hasExplicitDefault
                ? (! $defaultAssigned && ! empty($row['is_default']))
                : ($index === 0);
            if ($isDefault) {
                $defaultAssigned = true;
            }

            $variantUnit = trim((string) ($row['unit'] ?? ''));

            $payload = [
                'name'             => trim((string) ($row['name'] ?? '')),
                'sku'              => $this->normalizer->nullableTrim($row['sku'] ?? null),
                'price'            => max(0, (float) ($row['price'] ?? 0)),
                'compare_at_price' => (isset($row['compare_at_price']) && $row['compare_at_price'] !== '')
                    ? max(0, (float) $row['compare_at_price'])
                    : null,
                'unit'             => $variantUnit !== '' ? $variantUnit : ($product->unit ?: 'cái'),
                'min_order_qty'    => max(1, (int) ($row['min_order_qty'] ?? 1)),
                'is_default'       => $isDefault,
                'is_active'        => array_key_exists('is_active', $row) ? (bool) $row['is_active'] : true,
                'sort_order'       => $index,
            ];

            $variantId = isset($row['id']) ? (int) $row['id'] : 0;
            if ($variantId > 0 && $existingMap->has($variantId)) {
                /** @var ProductVariant $variant */
                $variant = $existingMap->get($variantId);
                // Biến thể đã tạo không cho sửa `stock_qty` ở Product; chỉ quản lý qua module Tồn kho.
                $variant->update($payload);
                $syncedVariant = $variant;
            } else {
                $payload['stock_qty'] = (isset($row['stock_qty']) && $row['stock_qty'] !== '')
                    ? max(0, (int) $row['stock_qty'])
                    : 0;
                $syncedVariant = $product->variants()->create($payload);
                $createdVariantIds[] = (int) $syncedVariant->id;
            }

            if (array_key_exists('price_tiers', $row)) {
                $minTierQty = $this->syncPriceTiers(
                    productId: (int) $product->id,
                    variantId: (int) $syncedVariant->id,
                    rows: is_array($row['price_tiers']) ? $row['price_tiers'] : [],
                );

                // Khi SKU đã cấu hình mốc giá, đồng bộ MOQ = mốc số lượng nhỏ nhất.
                if ($minTierQty !== null && (int) $syncedVariant->min_order_qty !== $minTierQty) {
                    $syncedVariant->update(['min_order_qty' => $minTierQty]);
                }
            }
        }

        return [
            'created_variant_ids' => $createdVariantIds,
            'deleted_variant_ids' => $deletedVariantIds,
        ];
    }

    /**
     * CHỨC NĂNG: Đồng bộ các mốc giá theo số lượng cho sản phẩm đơn lẻ (`product_variant_id IS NULL`).
     * INPUT: Product $product, array<int, array<string, mixed>> $rows. OUTPUT: ?int (`min_qty` nhỏ nhất nếu có).
     */
    public function syncProductPriceTiers(Product $product, array $rows): ?int
    {
        $minTierQty = $this->syncPriceTiers((int) $product->id, null, $rows);

        if (! $product->has_variants && $minTierQty !== null && (int) $product->min_order_qty !== $minTierQty) {
            $product->update(['min_order_qty' => $minTierQty]);
        }

        return $minTierQty;
    }

    /**
     * CHỨC NĂNG: Thay thế danh sách mốc giá theo số lượng cho 1 sản phẩm đơn lẻ hoặc 1 SKU biến thể.
     *
     * @param  array<int, mixed>  $rows
     * @return ?int Mốc `min_qty` nhỏ nhất sau khi đồng bộ (`null` nếu danh sách rỗng).
     */
    private function syncPriceTiers(int $productId, ?int $variantId, array $rows): ?int
    {
        $deleteQuery = ProductPriceTier::query()->where('product_id', $productId);
        if ($variantId === null) {
            $deleteQuery->whereNull('product_variant_id');
        } else {
            $deleteQuery->where('product_variant_id', $variantId);
        }
        $deleteQuery->delete();

        // Lọc bỏ dòng không hợp lệ và khử trùng theo `min_qty`, sắp xếp tăng dần.
        $byMinQty = [];
        foreach ($rows as $tierRow) {
            if (! is_array($tierRow)) {
                continue;
            }

            $minQty = isset($tierRow['min_qty']) ? (int) $tierRow['min_qty'] : 0;
            if ($minQty < 1) {
                continue;
            }

            $rawMax = $tierRow['max_qty'] ?? null;
            $maxQty = ($rawMax !== null && $rawMax !== '' && is_numeric($rawMax))
                ? max($minQty, (int) $rawMax)
                : null;

            $rawPrice = $tierRow['price'] ?? 0;
            $price = is_numeric($rawPrice) ? max(0, (float) $rawPrice) : 0.0;
            $note = $this->normalizer->nullableTrim($tierRow['note'] ?? null);

            $byMinQty[$minQty] = [
                'product_id'         => $productId,
                'product_variant_id' => $variantId,
                'min_qty'            => $minQty,
                'max_qty'            => $maxQty,
                'price'              => $price,
                'note'               => $note,
            ];
        }

        if ($byMinQty === []) {
            return null;
        }

        ksort($byMinQty);
        $now = now();
        $insertRows = [];
        foreach ($byMinQty as $item) {
            $insertRows[] = array_merge($item, [
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        ProductPriceTier::query()->insert($insertRows);

        return (int) array_key_first($byMinQty);
    }
}
