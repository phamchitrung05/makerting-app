<?php

namespace Modules\Product\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\Taxonomy\Models\Category;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `ProductServiceList`.
 * =====================================================================
 */
class ProductServiceTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'product_service';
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
                'key'         => 'is_active',
                'label'       => 'Trạng thái',
                'type'        => 'boolean',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Đang áp dụng', 'value' => '1'],
                    ['title' => 'Đang tạm ẩn', 'value' => '0'],
                ],
            ],
            [
                'key'         => 'category_id',
                'label'       => 'Danh mục áp dụng',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => $categories,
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
            ['key' => 'name', 'title' => 'Tên dịch vụ', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'price', 'title' => 'Tiền dịch vụ', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'categories', 'title' => 'Danh mục áp dụng', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'sort_order', 'title' => 'Thứ tự', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'is_active', 'title' => 'Trạng thái', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'updated_at', 'title' => 'Cập nhật', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            [
                'key'      => 'is_active',
                'callback' => static function (Builder $q, mixed $val): void {
                    $parsed = filter_var($val, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                    if ($parsed !== null) {
                        $q->activeStatus($parsed);
                    }
                },
            ],
            [
                'key'      => 'category_id',
                'callback' => static fn (Builder $q, mixed $val) => $q->category(is_numeric($val) ? (int) $val : null),
            ],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }
}
