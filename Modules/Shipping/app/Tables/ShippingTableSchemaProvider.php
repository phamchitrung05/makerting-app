<?php

namespace Modules\Shipping\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `ShippingList`.
 * =====================================================================
 */
class ShippingTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'shipping';
    }

    public function requiredPermission(): ?string
    {
        return 'shipping.view';
    }

    public function filters(): array
    {
        $methodOptions = [];
        if (interface_exists(ShippingDirectoryContract::class) && app()->bound(ShippingDirectoryContract::class)) {
            /** @var ShippingDirectoryContract $directory */
            $directory = app(ShippingDirectoryContract::class);
            foreach ($directory->methodOptions(true) as $method) {
                $methodOptions[] = [
                    'title' => (string) ($method['name'] ?? $method['label'] ?? $method['code']),
                    'value' => (string) ($method['code'] ?? $method['value']),
                ];
            }
        }

        if ($methodOptions === []) {
            $methodOptions = array_map(
                static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                ShippingMethod::toOptions(),
            );
        }

        return [
            [
                'key'         => 'status',
                'label'       => 'Trạng thái',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    ShipmentStatus::toOptions(),
                ),
            ],
            [
                'key'         => 'shipment_type',
                'label'       => 'Loại phiếu',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    ShipmentType::toOptions(),
                ),
            ],
            [
                'key'         => 'shipping_method',
                'label'       => 'Hình thức giao',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => $methodOptions,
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
            ['key' => 'shipment_code', 'title' => 'Mã phiếu', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'customer_name', 'title' => 'Khách hàng / Người nhận', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'items', 'title' => 'Hàng xuất đợt này', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'shipping_fee', 'title' => 'Vận chuyển & Cước', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'created_at', 'title' => 'Ngày tạo', 'sortable' => true, 'default_visible' => true, 'locked' => false],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            ['key' => 'shipment_type', 'column' => 'shipment_type', 'operator' => 'eq'],
            ['key' => 'shipping_method', 'column' => 'shipping_method', 'operator' => 'eq'],
            ['key' => 'customer_id', 'column' => 'customer_id', 'operator' => 'int'],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }
}
