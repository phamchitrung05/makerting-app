<?php

namespace Modules\Product\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\Product\Enums\ProductStatus;
use Modules\Taxonomy\Models\Category;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `ProductList`.
 * =====================================================================
 */
class ProductTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'product';
    }

    public function requiredPermission(): ?string
    {
        return 'product.view';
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
                    ProductStatus::options(),
                ),
            ],
            [
                'key'         => 'category_id',
                'label'       => 'Danh mục',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => $categories,
            ],
            [
                'key'         => 'is_featured',
                'label'       => 'Nổi bật',
                'type'        => 'boolean',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Sản phẩm nổi bật', 'value' => '1'],
                    ['title' => 'Sản phẩm thường', 'value' => '0'],
                ],
            ],
            [
                'key'   => 'created_from',
                'label' => 'Từ ngày',
                'type'  => 'date',
            ],
            [
                'key'   => 'created_to',
                'label' => 'Đến ngày',
                'type'  => 'date',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'name', 'title' => 'Sản phẩm', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'categories', 'title' => 'Danh mục', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'price', 'title' => 'Giá tham khảo', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'min_order_qty', 'title' => 'MOQ / Tồn kho', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'updated_at', 'title' => 'Cập nhật', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            [
                'key'      => 'category_id',
                'callback' => static fn (Builder $q, mixed $val) => $q->category(is_numeric($val) ? (int) $val : null),
            ],
            ['key' => 'is_featured', 'column' => 'is_featured', 'operator' => 'boolean'],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }
}
