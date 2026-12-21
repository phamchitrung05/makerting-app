<?php

namespace Modules\Customer\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `CustomerList`.
 * =====================================================================
 */
class CustomerTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'customer';
    }

    public function requiredPermission(): ?string
    {
        return 'customer.view';
    }

    public function filters(): array
    {
        return [
            [
                'key'         => 'is_active',
                'label'       => 'Trạng thái',
                'type'        => 'boolean',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Đang hoạt động', 'value' => '1'],
                    ['title' => 'Ngưng hoạt động', 'value' => '0'],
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
            ['key' => 'name', 'title' => 'Khách hàng', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'brand_name', 'title' => 'Thương hiệu', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'phone', 'title' => 'Số điện thoại', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'address', 'title' => 'Địa chỉ', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'note', 'title' => 'Ghi chú', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'is_active', 'title' => 'Trạng thái', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'orders_count', 'title' => 'Số đơn', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'last_order', 'title' => 'Đơn gần nhất', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'created_at', 'title' => 'Ngày tạo', 'sortable' => true, 'default_visible' => true, 'locked' => false],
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
                        $q->active($parsed);
                    }
                },
            ],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }
}
