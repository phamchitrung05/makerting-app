<?php

namespace Modules\Inventory\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\Inventory\Enums\InventoryStockStatus;
use Modules\Taxonomy\Models\Category;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `InventoryList`.
 * =====================================================================
 */
class InventoryTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'inventory';
    }

    public function requiredPermission(): ?string
    {
        return 'inventory.view';
    }

    public function filters(): array
    {
        $categories = class_exists(Category::class)
            ? Category::query()
                ->where(static function ($q): void {
                    $q->where('scope', 'product')->orWhereNull('scope');
                })
                ->where('status', 'active')
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(static fn (Category $cat): array => [
                    'title' => (string) $cat->name,
                    'value' => (int) $cat->id,
                ])
                ->values()
                ->all()
            : [];

        return [
            [
                'key'         => 'status',
                'label'       => 'Trạng thái',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    InventoryStockStatus::options(),
                ),
            ],
            [
                'key'         => 'category_id',
                'label'       => 'Danh mục sản phẩm',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => $categories,
            ],
            [
                'key'   => 'updated_from',
                'label' => 'Cập nhật từ ngày',
                'type'  => 'date',
            ],
            [
                'key'   => 'updated_to',
                'label' => 'Đến ngày',
                'type'  => 'date',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'product_name', 'title' => 'Sản phẩm', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'sku_count', 'title' => 'Số SKU', 'sortable' => true, 'align' => 'center', 'default_visible' => true, 'locked' => false],
            ['key' => 'on_hand_qty', 'title' => 'Tồn kho', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'reserved_qty', 'title' => 'Giữ chỗ đơn', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'available_qty', 'title' => 'Có thể bán', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'updated_at', 'title' => 'Cập nhật', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'updated_from', 'column' => 'updated_at', 'operator' => 'date_gte'],
            ['key' => 'updated_to', 'column' => 'updated_at', 'operator' => 'date_lte'],
        ]);
    }
}
