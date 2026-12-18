<?php

namespace Modules\Product\Services\Product;

use Modules\Product\Enums\ProductStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu thuộc tính & thông số bảng `products`.
 * =====================================================================
 *
 * Tách từ `ProductService` vào thư mục con `Services/Product/` để giữ
 * trách nhiệm chuẩn hóa payload INSERT/UPDATE tách biệt khỏi transaction
 * điều phối quan hệ.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - prepareAttributes(array $data, bool $isCreate, ?int $userId): chuẩn hóa cột `products`.
 * - normalizeSpecifications(mixed $specs): lọc và chuẩn hóa mảng `{ label, value }`.
 * - nullableTrim(mixed $value): cắt khoảng trắng và trả `null` nếu rỗng.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng dữ liệu đã validate từ `StoreProductRequest` / `UpdateProductRequest`.
 * - OUTPUT: Mảng thuộc tính sạch sẵn sàng ghi vào bảng `products`.
 * =====================================================================
 */
class ProductAttributeNormalizer
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa dữ liệu bảng `products` trước khi INSERT/UPDATE.
     * =====================================================================
     *
     * INPUT: array<string, mixed> $data, bool $isCreate, ?int $userId.
     * OUTPUT: array<string, mixed>.
     * =====================================================================
     */
    public function prepareAttributes(array $data, bool $isCreate, ?int $userId): array
    {
        $attributes = [];

        if ($isCreate || array_key_exists('name', $data)) {
            $attributes['name'] = trim((string) ($data['name'] ?? ''));
        }

        if ($isCreate || array_key_exists('sku', $data)) {
            $attributes['sku'] = $this->nullableTrim($data['sku'] ?? null);
        }

        if ($isCreate || array_key_exists('short_description', $data)) {
            $attributes['short_description'] = $this->nullableTrim($data['short_description'] ?? null);
        }

        if ($isCreate || array_key_exists('description', $data)) {
            $attributes['description'] = $this->nullableTrim($data['description'] ?? null);
        }

        if ($isCreate || array_key_exists('consultation_notes', $data)) {
            $attributes['consultation_notes'] = $this->nullableTrim($data['consultation_notes'] ?? null);
        }

        if ($isCreate || array_key_exists('specifications', $data)) {
            $attributes['specifications_json'] = $this->normalizeSpecifications($data['specifications'] ?? []);
        }

        if ($isCreate || array_key_exists('price', $data)) {
            $attributes['price'] = max(0, (float) ($data['price'] ?? 0));
        }

        if ($isCreate || array_key_exists('compare_at_price', $data)) {
            $rawCompare = $data['compare_at_price'] ?? null;
            $attributes['compare_at_price'] = ($rawCompare !== null && $rawCompare !== '')
                ? max(0, (float) $rawCompare)
                : null;
        }

        if ($isCreate || array_key_exists('unit', $data)) {
            $unit = trim((string) ($data['unit'] ?? ''));
            $attributes['unit'] = $unit !== '' ? $unit : 'cái';
        }

        if ($isCreate || array_key_exists('min_order_qty', $data)) {
            $attributes['min_order_qty'] = max(1, (int) ($data['min_order_qty'] ?? 1));
        }

        if ($isCreate) {
            $rawStock = $data['stock_qty'] ?? 0;
            $attributes['stock_qty'] = ($rawStock !== null && $rawStock !== '')
                ? max(0, (int) $rawStock)
                : 0;
        }

        if ($isCreate || array_key_exists('status', $data)) {
            $attributes['status'] = (string) ($data['status'] ?? ProductStatus::Active->value);
        }

        if ($isCreate || array_key_exists('has_variants', $data)) {
            $hasVariants = array_key_exists('has_variants', $data)
                ? (bool) $data['has_variants']
                : (! empty($data['variants']) && is_array($data['variants']));
            $attributes['has_variants'] = $hasVariants;
        }

        if ($isCreate || array_key_exists('is_featured', $data)) {
            $attributes['is_featured'] = (bool) ($data['is_featured'] ?? false);
        }

        if ($isCreate || array_key_exists('sort_order', $data)) {
            $attributes['sort_order'] = (int) ($data['sort_order'] ?? 0);
        }

        if ($userId !== null) {
            if ($isCreate) {
                $attributes['created_by'] = $userId;
            }
            $attributes['updated_by'] = $userId;
        }

        return $attributes;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa danh sách cặp thông số `{ label, value }`, loại bỏ dòng trống.
     * =====================================================================
     *
     * INPUT: mixed $specs.
     * OUTPUT: array<int, array{label: string, value: string}>.
     * =====================================================================
     */
    public function normalizeSpecifications(mixed $specs): array
    {
        if (! is_array($specs)) {
            return [];
        }

        $normalized = [];
        foreach ($specs as $row) {
            if (! is_array($row)) {
                continue;
            }

            $label = trim((string) ($row['label'] ?? ''));
            $value = trim((string) ($row['value'] ?? ''));
            if ($label === '' && $value === '') {
                continue;
            }

            $normalized[] = [
                'label' => $label,
                'value' => $value,
            ];
        }

        return $normalized;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Cắt khoảng trắng hai đầu và trả `null` nếu chuỗi rỗng.
     * =====================================================================
     *
     * INPUT: mixed $value.
     * OUTPUT: ?string.
     * =====================================================================
     */
    public function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
