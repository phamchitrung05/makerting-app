<?php

namespace Modules\Order\Services;

use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa, liên kết SKU (biến thể hoặc SKU mặc định)
 * và chụp ảnh lịch sử (`snapshot`) cho từng dòng `order_items`.
 * =====================================================================
 *
 * Bảo đảm khi lên đơn:
 * - Nếu chọn `product_variant_id` (SKU biến thể) -> lấy thông tin & giá SKU đó
 *   làm snapshot lịch sử (vẫn tôn trọng đơn giá nhập tay nếu có truyền rõ).
 * - Nếu chọn `product_id` không có biến thể (hoặc không truyền biến thể) ->
 *   tự động liên kết vào SKU mặc định của `Product` (`products.sku`) nếu còn
 *   hoặc khớp SKU biến thể theo mã `sku` gửi lên.
 * - Nếu nhân viên nhập tay hoàn toàn (`product_id = null`) -> giữ nguyên dữ
 *   liệu nhập tay.
 * - Khi sửa đơn hàng mà SKU cũ đã bị xóa cứng ở catalog -> giữ nguyên snapshot
 *   lịch sử của đơn hàng thay vì báo lỗi.
 * =====================================================================
 */
class OrderItemSnapshotResolver
{
    /**
     * CHỨC NĂNG: Chuẩn hóa toàn bộ danh sách dòng hàng trước khi ghi `order_items`.
     *
     * @param  array<int, mixed>  $rows
     * @return list<array<string, mixed>>
     */
    public function resolveAll(array $rows): array
    {
        $catalogLoaded = class_exists(Product::class) && class_exists(ProductVariant::class);

        $variantIds = [];
        $productIds = [];
        if ($catalogLoaded) {
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    continue;
                }
                if (! empty($row['product_variant_id'])) {
                    $variantIds[] = (int) $row['product_variant_id'];
                }
                if (! empty($row['product_id'])) {
                    $productIds[] = (int) $row['product_id'];
                }
            }
        }

        $variantsById = ($catalogLoaded && $variantIds !== [])
            ? ProductVariant::query()
                ->with('product')
                ->whereIn('id', array_values(array_unique($variantIds)))
                ->get()
                ->keyBy('id')
            : collect();

        foreach ($variantsById as $variant) {
            if ($variant->product_id) {
                $productIds[] = (int) $variant->product_id;
            }
        }

        $productsById = ($catalogLoaded && $productIds !== [])
            ? Product::query()
                ->with(['variants' => static fn ($q) => $q->where('is_active', true)->orderBy('sort_order')])
                ->whereIn('id', array_values(array_unique($productIds)))
                ->get()
                ->keyBy('id')
            : collect();

        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $normalized[] = $this->resolveRow($row, $index, $variantsById, $productsById);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  \Illuminate\Support\Collection<int, ProductVariant>  $variantsById
     * @param  \Illuminate\Support\Collection<int, Product>  $productsById
     * @return array<string, mixed>
     */
    private function resolveRow(array $row, int $index, $variantsById, $productsById): array
    {
        $qty = max(1, (int) ($row['quantity'] ?? 1));
        $hasExplicitPrice = array_key_exists('unit_price', $row) && $row['unit_price'] !== null && $row['unit_price'] !== '';
        $submittedPrice = $hasExplicitPrice ? max(0, (float) $row['unit_price']) : null;

        $submittedProductId = ! empty($row['product_id']) ? (int) $row['product_id'] : null;
        $submittedVariantId = ! empty($row['product_variant_id']) ? (int) $row['product_variant_id'] : null;
        $submittedProductName = trim((string) ($row['product_name'] ?? ''));
        $submittedVariantName = $this->nullableTrim($row['variant_name'] ?? null);
        $submittedSku = $this->nullableTrim($row['sku'] ?? null);
        $submittedUnit = trim((string) ($row['unit'] ?? ''));

        /** @var ?ProductVariant $variant */
        $variant = $submittedVariantId !== null ? $variantsById->get($submittedVariantId) : null;

        /** @var ?Product $product */
        $product = $variant?->product ?? ($submittedProductId !== null ? $productsById->get($submittedProductId) : null);

        // Nếu chỉ có `product_id` (chưa có `product_variant_id`), kiểm tra `sku` gửi lên có khớp biến thể đang bật không.
        if ($variant === null && $product !== null && $submittedSku !== null) {
            $matchedVariant = $product->variants->first(
                static fn (ProductVariant $v): bool => $v->sku !== null && strcasecmp((string) $v->sku, $submittedSku) === 0
            );
            if ($matchedVariant !== null && ($product->sku === null || strcasecmp((string) $product->sku, $submittedSku) !== 0)) {
                $variant = $matchedVariant;
                $submittedVariantId = (int) $matchedVariant->id;
            }
        }

        if ($variant !== null) {
            $productId = (int) ($variant->product_id ?: $submittedProductId);
            $productName = $submittedProductName !== '' ? $submittedProductName : (string) ($product?->name ?? '');
            $variantName = $submittedVariantName ?? $this->nullableTrim($variant->name);
            $sku = $submittedSku ?? $this->nullableTrim($variant->sku);
            $unit = $submittedUnit !== '' ? $submittedUnit : (string) ($variant->unit ?: ($product?->unit ?: 'cái'));
            $unitPrice = $submittedPrice ?? max(0, (float) $variant->price);
        } elseif ($product !== null) {
            // Không có biến thể (hoặc không chọn biến thể) -> liên kết vào SKU mặc định của Product.
            $defaultSku = $this->nullableTrim($product->sku);
            $fallbackUnit = null;
            if ($defaultSku === null && $product->variants->isNotEmpty()) {
                $fallbackVariant = $product->variants->firstWhere('is_default', true) ?? $product->variants->first();
                if ($fallbackVariant !== null) {
                    $submittedVariantId = (int) $fallbackVariant->id;
                    $variantName = $submittedVariantName ?? $this->nullableTrim($fallbackVariant->name);
                    $defaultSku = $this->nullableTrim($fallbackVariant->sku);
                    $fallbackPrice = (float) $fallbackVariant->price;
                    $fallbackUnit = $fallbackVariant->unit ?: null;
                }
            }

            $productId = (int) $product->id;
            $productName = $submittedProductName !== '' ? $submittedProductName : (string) $product->name;
            $variantName = $variantName ?? $submittedVariantName;
            $sku = $submittedSku ?? $defaultSku;
            $unit = $submittedUnit !== '' ? $submittedUnit : (string) ($fallbackUnit ?: ($product->unit ?: 'cái'));
            $unitPrice = $submittedPrice ?? max(0, $fallbackPrice ?? (float) $product->price);
        } else {
            // Dòng nhập tay hoặc đơn cũ có SKU/sản phẩm đã bị xóa cứng khỏi catalog -> giữ nguyên snapshot lịch sử.
            $productId = $submittedProductId;
            $productName = $submittedProductName;
            $variantName = $submittedVariantName;
            $sku = $submittedSku;
            $unit = $submittedUnit !== '' ? $submittedUnit : 'cái';
            $unitPrice = $submittedPrice ?? 0.0;
        }

        return [
            'product_id'          => $productId,
            'product_variant_id'  => $submittedVariantId,
            'product_name'        => $productName,
            'variant_name'        => $variantName,
            'sku'                 => $sku,
            'unit'                => $unit,
            'quantity'            => $qty,
            'unit_price'          => $unitPrice,
            'line_total'          => round($qty * $unitPrice, 2),
            'specifications_note' => $this->nullableTrim($row['specifications_note'] ?? null),
            'sort_order'          => $index,
        ];
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
