<?php

namespace Modules\Order\Services;

use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductPriceTier;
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
    public function resolveAll(array $rows, ?Collection $existingItems = null): array
    {
        $catalogLoaded = class_exists(Product::class) && class_exists(ProductVariant::class);

        $variantIds = [];
        $productIds = [];
        $serviceIds = [];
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
                if (! empty($row['product_service_id'])) {
                    $serviceIds[] = (int) $row['product_service_id'];
                }
            }
        } else {
            foreach ($rows as $row) {
                if (is_array($row) && ! empty($row['product_service_id'])) {
                    $serviceIds[] = (int) $row['product_service_id'];
                }
            }
        }

        $variantsById = ($catalogLoaded && $variantIds !== [])
            ? ProductVariant::query()
                ->with(['product.priceTiers', 'priceTiers'])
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
                ->with([
                    'priceTiers',
                    'variants' => static fn ($q) => $q->where('is_active', true)->with('priceTiers')->orderBy('sort_order'),
                    'categories:id,name',
                ])
                ->whereIn('id', array_values(array_unique($productIds)))
                ->get()
                ->keyBy('id')
            : collect();

        $serviceDirectory = (interface_exists(ProductServiceDirectoryContract::class) && app()->bound(ProductServiceDirectoryContract::class))
            ? app(ProductServiceDirectoryContract::class)
            : null;
        $servicesById = ($serviceDirectory !== null && $serviceIds !== [])
            ? $serviceDirectory->findByIds($serviceIds)
            : [];

        $existingByKey = collect();
        if ($existingItems !== null) {
            foreach ($existingItems as $prevItem) {
                $key = ((int) ($prevItem->product_id ?? 0)) . ':' . ((int) ($prevItem->product_service_id ?? 0));
                if (! $existingByKey->has($key)) {
                    $existingByKey->put($key, $prevItem);
                }
            }
        }

        $normalized = [];
        foreach (array_values($rows) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }

            $normalized[] = $this->resolveRow($row, $index, $variantsById, $productsById, $servicesById, $existingByKey);
        }

        return $normalized;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  Collection<int, ProductVariant>  $variantsById
     * @param  Collection<int, Product>  $productsById
     * @param  array<int, array<string, mixed>>  $servicesById
     * @param  Collection<string, mixed>  $existingByKey
     * @return array<string, mixed>
     */
    private function resolveRow(array $row, int $index, $variantsById, $productsById, array $servicesById = [], $existingByKey = null): array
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
            $unitPrice = $submittedPrice ?? ProductPriceTier::resolvePriceForQuantity(
                $variant->priceTiers ?? [],
                $qty,
                (float) $variant->price,
            );
        } elseif ($product !== null) {
            // Không có biến thể (hoặc không chọn biến thể) -> liên kết vào SKU mặc định của Product.
            $defaultSku = $this->nullableTrim($product->sku);
            $fallbackUnit = null;
            $fallbackTiers = $product->priceTiers ?? [];
            if ($defaultSku === null && $product->variants->isNotEmpty()) {
                $fallbackVariant = $product->variants->firstWhere('is_default', true) ?? $product->variants->first();
                if ($fallbackVariant !== null) {
                    $submittedVariantId = (int) $fallbackVariant->id;
                    $variantName = $submittedVariantName ?? $this->nullableTrim($fallbackVariant->name);
                    $defaultSku = $this->nullableTrim($fallbackVariant->sku);
                    $fallbackPrice = (float) $fallbackVariant->price;
                    $fallbackUnit = $fallbackVariant->unit ?: null;
                    $fallbackTiers = $fallbackVariant->priceTiers ?? [];
                }
            }

            $productId = (int) $product->id;
            $productName = $submittedProductName !== '' ? $submittedProductName : (string) $product->name;
            $variantName = $variantName ?? $submittedVariantName;
            $sku = $submittedSku ?? $defaultSku;
            $unit = $submittedUnit !== '' ? $submittedUnit : (string) ($fallbackUnit ?: ($product->unit ?: 'cái'));
            $unitPrice = $submittedPrice ?? ProductPriceTier::resolvePriceForQuantity(
                $fallbackTiers,
                $qty,
                $fallbackPrice ?? (float) $product->price,
            );
        } else {
            // Dòng nhập tay hoặc đơn cũ có SKU/sản phẩm đã bị xóa cứng khỏi catalog -> giữ nguyên snapshot lịch sử.
            $productId = $submittedProductId;
            $productName = $submittedProductName;
            $variantName = $submittedVariantName;
            $sku = $submittedSku;
            $unit = $submittedUnit !== '' ? $submittedUnit : 'cái';
            $unitPrice = $submittedPrice ?? 0.0;
        }

        $specNote = $this->nullableTrim($row['specifications_note'] ?? null);
        $servicePayload = $this->resolveServiceSnapshot(
            $row,
            $index,
            $qty,
            $productId,
            $productName,
            $product,
            $specNote,
            $servicesById,
            $existingByKey,
        );

        $resolvedItem = [
            'product_id'          => $productId,
            'product_variant_id'  => $submittedVariantId,
            'product_name'        => $productName,
            'variant_name'        => $variantName,
            'sku'                 => $sku,
            'unit'                => $unit,
            'quantity'            => $qty,
            'unit_price'          => $unitPrice,
            'line_total'          => round($qty * $unitPrice, 2),
            'specifications_note' => $specNote,
            'note'                => $this->nullableTrim($row['note'] ?? null),
            'product_service_id'  => $servicePayload['product_service_id'],
            'service_name'        => $servicePayload['service_name'],
            'service_unit_price'  => $servicePayload['service_unit_price'],
            'service_total'       => $servicePayload['service_total'],
            'sort_order'          => $index,
        ];

        if (array_key_exists('attachment_media_ids', $row) && is_array($row['attachment_media_ids'])) {
            $resolvedItem['attachment_media_ids'] = array_values(array_unique(array_filter(
                array_map('intval', $row['attachment_media_ids']),
                static fn (int $id): bool => $id > 0,
            )));
        }

        return $resolvedItem;
    }

    /**
     * CHỨC NĂNG: Validate danh mục áp dụng & tạo snapshot tiền dịch vụ cho 1 dòng đơn hàng.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, array<string, mixed>>  $servicesById
     * @param  Collection<string, mixed>|null  $existingByKey
     * @return array{product_service_id: ?int, service_name: ?string, service_unit_price: float, service_total: float}
     */
    private function resolveServiceSnapshot(
        array $row,
        int $index,
        int $qty,
        ?int $productId,
        string $productName,
        ?Product $product,
        ?string $specNote,
        array $servicesById,
        $existingByKey,
    ): array {
        $submittedServiceId = ! empty($row['product_service_id']) ? (int) $row['product_service_id'] : null;

        if ($submittedServiceId === null) {
            if ($specNote !== null) {
                $rate = OrderPricingService::SERVICE_FEE_PER_UNIT;

                return [
                    'product_service_id' => null,
                    'service_name'       => 'In ly theo yêu cầu',
                    'service_unit_price' => $rate,
                    'service_total'      => round($qty * $rate, 2),
                ];
            }

            return [
                'product_service_id' => null,
                'service_name'       => null,
                'service_unit_price' => 0.0,
                'service_total'      => 0.0,
            ];
        }

        $prevKey = ((int) ($productId ?? 0)) . ':' . $submittedServiceId;
        $prevItem = $existingByKey?->get($prevKey);

        $service = $servicesById[$submittedServiceId] ?? null;
        if ($service === null) {
            if ($prevItem !== null) {
                $prevRate = max(0, (float) ($prevItem->service_unit_price ?? 0));

                return [
                    'product_service_id' => $submittedServiceId,
                    'service_name'       => (string) ($prevItem->service_name ?: 'Dịch vụ'),
                    'service_unit_price' => $prevRate,
                    'service_total'      => round($qty * $prevRate, 2),
                ];
            }

            throw ValidationException::withMessages([
                "items.{$index}.product_service_id" => ['Loại hình dịch vụ được chọn không tồn tại trong hệ thống.'],
            ]);
        }

        if (! ($service['is_active'] ?? false) && $prevItem === null) {
            throw ValidationException::withMessages([
                "items.{$index}.product_service_id" => ["Dịch vụ \"{$service['name']}\" hiện đang tạm ẩn."],
            ]);
        }

        if ($product !== null && $prevItem === null) {
            $productCatIds = $product->categories->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            $serviceCatIds = array_map('intval', $service['category_ids'] ?? []);
            if ($serviceCatIds !== [] && array_intersect($productCatIds, $serviceCatIds) === []) {
                throw ValidationException::withMessages([
                    "items.{$index}.product_service_id" => [
                        "Dịch vụ \"{$service['name']}\" không thuộc danh mục áp dụng của sản phẩm \"{$productName}\".",
                    ],
                ]);
            }
        }

        $servicePrice = $prevItem !== null && (float) ($prevItem->service_unit_price ?? 0) > 0
            ? (float) $prevItem->service_unit_price
            : max(0, (float) ($service['price'] ?? 0));

        return [
            'product_service_id' => $submittedServiceId,
            'service_name'       => (string) ($prevItem?->service_name ?: $service['name']),
            'service_unit_price' => $servicePrice,
            'service_total'      => round($qty * $servicePrice, 2),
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
