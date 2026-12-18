<?php

namespace Modules\Product\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Product\Models\ProductServiceItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu JSON cho `ProductServiceItem`.
 * =====================================================================
 *
 * @mixin ProductServiceItem
 */
class ProductServiceItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $categories = $this->resource->relationLoaded('categories')
            ? $this->categories
            : $this->categories()->get();

        $categoryRows = $categories->map(static fn ($cat): array => [
            'id'   => (int) $cat->id,
            'name' => $cat->name,
        ])->values()->all();

        return [
            'id'           => (int) $this->id,
            'name'         => $this->name,
            'price'        => (float) $this->price,
            'is_active'    => (bool) $this->is_active,
            'sort_order'   => (int) $this->sort_order,
            'category_ids' => array_map(static fn (array $c): int => (int) $c['id'], $categoryRows),
            'categories'   => $categoryRows,
            'created_at'   => $this->created_at?->toIso8601String(),
            'updated_at'   => $this->updated_at?->toIso8601String(),
        ];
    }
}
