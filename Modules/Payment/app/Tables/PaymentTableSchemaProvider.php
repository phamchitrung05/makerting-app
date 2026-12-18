<?php

namespace Modules\Payment\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `PaymentList`.
 * =====================================================================
 */
class PaymentTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'payment';
    }

    public function requiredPermission(): ?string
    {
        return 'payment.view';
    }

    public function filters(): array
    {
        return [
            [
                'key'         => 'transaction_type',
                'label'       => 'Loại giao dịch',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    PaymentTransactionType::toOptions(),
                ),
            ],
            [
                'key'         => 'method',
                'label'       => 'Phương thức',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    PaymentMethod::toOptions(),
                ),
            ],
            [
                'key'         => 'status',
                'label'       => 'Trạng thái',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    PaymentStatus::toOptions(),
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
                'key'   => 'paid_from',
                'label' => 'Ngày thu từ',
                'type'  => 'date',
            ],
            [
                'key'   => 'paid_to',
                'label' => 'Đến ngày',
                'type'  => 'date',
            ],
        ];
    }

    public function columns(): array
    {
        return [
            ['key' => 'payment_code', 'title' => 'Mã giao dịch', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'customer_name', 'title' => 'Đơn hàng & Khách', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'method', 'title' => 'Loại & Phương thức', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'amount', 'title' => 'Số tiền', 'sortable' => true, 'align' => 'end', 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'paid_at', 'title' => 'Ngày thu', 'sortable' => true, 'default_visible' => true, 'locked' => false],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'transaction_type', 'column' => 'transaction_type', 'operator' => 'eq'],
            ['key' => 'method', 'column' => 'method', 'operator' => 'eq'],
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            ['key' => 'customer_id', 'column' => 'customer_id', 'operator' => 'int'],
            ['key' => 'paid_from', 'column' => 'paid_at', 'operator' => 'date_gte'],
            ['key' => 'paid_to', 'column' => 'paid_at', 'operator' => 'date_lte'],
        ]);
    }
}
