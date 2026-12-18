<?php

namespace Modules\Product\Services;

use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Product\Models\ProductServiceItem;
use Modules\Taxonomy\Models\Category;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Triển khai `ProductServiceDirectoryContract` cung cấp danh mục dịch vụ cho `Order`.
 * =====================================================================
 */
class ProductServiceDirectoryService implements ProductServiceDirectoryContract
{
    public function serviceOptions(bool $activeOnly = true): array
    {
        $query = ProductServiceItem::query()
            ->with(['categories:id,name'])
            ->orderBy('sort_order')
            ->orderBy('name');

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->get()
            ->map(static fn (ProductServiceItem $item): array => self::mapRow($item))
            ->values()
            ->all();
    }

    public function findByIds(array $ids): array
    {
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        if ($cleanIds === []) {
            return [];
        }

        return ProductServiceItem::withTrashed()
            ->with(['categories:id,name'])
            ->whereIn('id', $cleanIds)
            ->get()
            ->mapWithKeys(static fn (ProductServiceItem $item): array => [
                (int) $item->id => self::mapRow($item),
            ])
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private static function mapRow(ProductServiceItem $item): array
    {
        $categories = $item->categories->map(static fn (Category $cat): array => [
            'id'   => (int) $cat->id,
            'name' => $cat->name,
        ])->values()->all();

        return [
            'id'           => (int) $item->id,
            'name'         => (string) $item->name,
            'price'        => (float) $item->price,
            'is_active'    => (bool) $item->is_active && $item->deleted_at === null,
            'sort_order'   => (int) $item->sort_order,
            'category_ids' => array_map(static fn (array $c): int => (int) $c['id'], $categories),
            'categories'   => $categories,
        ];
    }
}
