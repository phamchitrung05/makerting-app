<?php

namespace Modules\CustomerStock\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\CustomerStock\Enums\CustomerStockStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `CustomerStockList`.
 * =====================================================================
 */
class CustomerStockTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'customer_stock';
    }

    public function requiredPermission(): ?string
    {
        return 'customer_stock.view';
    }

    public function filters(): array
    {
        return [
            [
                'key'         => 'status',
                'label'       => 'Trạng thái',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    CustomerStockStatus::options(),
                ),
            ],
            [
                'key'         => 'customer_id',
                'label'       => 'Khách hàng',
                'type'        => 'remote_select',
                'placeholder' => 'Tất cả',
                'lookup_url'  => '/v1/admin/order/orders/lookup-customers',
                'item_title'  => 'name',
                'item_value'  => 'id',
            ],
            [
                'key'         => 'only_available',
                'label'       => 'Tình trạng tồn kho',
                'type'        => 'boolean',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Chỉ hiện đơn còn tồn', 'value' => '1'],
                ],
            ],
            [
                'key'   => 'stocked_from',
                'label' => 'Nhập kho từ ngày',
                'type'  => 'date',
            ],
            [
                'key'   => 'stocked_to',
                'label' => 'Đến ngày',
                'type'  => 'date',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'order_id', 'title' => 'Đơn hàng ký gửi', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'customer_name', 'title' => 'Khách hàng', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'product_name', 'title' => 'Sản phẩm trong đơn', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'initial_qty', 'title' => 'SL nhập', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'delivered_qty', 'title' => 'Đã lấy', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'remaining_qty', 'title' => 'Còn tại xưởng', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'stocked_at', 'title' => 'Ngày nhập kho', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            ['key' => 'customer_id', 'column' => 'customer_id', 'operator' => 'int'],
            [
                'key'      => 'only_available',
                'callback' => static function (Builder $q, mixed $val): void {
                    if (filter_var($val, FILTER_VALIDATE_BOOLEAN)) {
                        $q->where('remaining_qty', '>', 0);
                    }
                },
            ],
            ['key' => 'stocked_from', 'column' => 'stocked_at', 'operator' => 'date_gte'],
            ['key' => 'stocked_to', 'column' => 'stocked_at', 'operator' => 'date_lte'],
        ]);
    }
}
