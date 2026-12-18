<?php

namespace Modules\Product\Services;

use Illuminate\Support\Facades\DB;
use Modules\Product\Models\ProductServiceItem;
use Modules\Taxonomy\Models\Category;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý nghiệp vụ CRUD cho danh mục Dịch vụ sản phẩm.
 * =====================================================================
 */
class ProductServiceItemService
{
    /**
     * CHỨC NĂNG: Trả danh sách danh mục sản phẩm đang bật để gán vào dịch vụ.
     *
     * @return array{categories: list<array{id: int, name: string, scope: ?string}>}
     */
    public function options(): array
    {
        $categories = class_exists(Category::class)
            ? Category::query()
                ->where(static function ($q): void {
                    $q->where('scope', 'product')->orWhereNull('scope');
                })
                ->where('status', 'active')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name', 'scope'])
                ->map(static fn (Category $cat): array => [
                    'id'    => (int) $cat->id,
                    'name'  => $cat->name,
                    'scope' => $cat->scope,
                ])
                ->values()
                ->all()
            : [];

        return [
            'categories' => $categories,
        ];
    }

    /**
     * CHỨC NĂNG: Thống kê KPI tổng quan cho trang quản lý Dịch vụ.
     *
     * @return array{all: int, active: int, inactive: int}
     */
    public function stats(): array
    {
        $row = ProductServiceItem::query()
            ->selectRaw('COUNT(*) as total_count')
            ->selectRaw('SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) as active_count')
            ->selectRaw('SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) as inactive_count')
            ->first();

        return [
            'all'      => (int) ($row?->total_count ?? 0),
            'active'   => (int) ($row?->active_count ?? 0),
            'inactive' => (int) ($row?->inactive_count ?? 0),
        ];
    }

    /**
     * CHỨC NĂNG: Tạo mới một loại hình dịch vụ kèm đồng bộ danh mục áp dụng (`HasTaxonomy`).
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?int $userId = null): ProductServiceItem
    {
        return DB::transaction(function () use ($data, $userId): ProductServiceItem {
            $service = ProductServiceItem::query()->create([
                'name'       => trim((string) $data['name']),
                'price'      => round(max(0, (float) $data['price']), 2),
                'is_active'  => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : true,
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            $service->syncTaxonomyWithNew([
                'categories' => array_values(array_unique(array_map('intval', $data['category_ids'] ?? []))),
                'scope'      => 'product',
            ]);

            return $service->fresh(['categories']) ?? $service;
        });
    }

    /**
     * CHỨC NĂNG: Cập nhật thông tin loại hình dịch vụ và đồng bộ danh mục áp dụng.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(ProductServiceItem $service, array $data, ?int $userId = null): ProductServiceItem
    {
        return DB::transaction(function () use ($service, $data, $userId): ProductServiceItem {
            $locked = ProductServiceItem::query()->whereKey($service->id)->lockForUpdate()->firstOrFail();

            $locked->update([
                'name'       => array_key_exists('name', $data) ? trim((string) $data['name']) : $locked->name,
                'price'      => array_key_exists('price', $data) ? round(max(0, (float) $data['price']), 2) : $locked->price,
                'is_active'  => array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $locked->is_active,
                'sort_order' => array_key_exists('sort_order', $data) ? (int) $data['sort_order'] : $locked->sort_order,
                'updated_by' => $userId,
            ]);

            if (array_key_exists('category_ids', $data)) {
                $locked->syncTaxonomyWithNew([
                    'categories' => array_values(array_unique(array_map('intval', $data['category_ids'] ?? []))),
                    'scope'      => 'product',
                ]);
            }

            return $locked->fresh(['categories']) ?? $locked;
        });
    }

    /** CHỨC NĂNG: Xóa mềm loại hình dịch vụ (giữ toàn vẹn snapshot của đơn hàng cũ). */
    public function delete(ProductServiceItem $service): void
    {
        DB::transaction(static function () use ($service): void {
            $service->delete();
        });
    }
}
