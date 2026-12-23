<?php

namespace Modules\Order\Tables;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Modules\Core\Contracts\TableSchemaContract;
use Modules\Core\Services\TableFilterApplier;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Contracts\PaymentLedgerGuardContract;
use Modules\Order\Enums\OrderDeliveryStatus;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo Bộ lọc & Cột hiển thị chuẩn Core cho màn hình `OrderList`.
 * =====================================================================
 */
class OrderTableSchemaProvider implements TableSchemaContract
{
    public function scope(): string
    {
        return 'order';
    }

    public function requiredPermission(): ?string
    {
        return 'order.view';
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
                    OrderStatus::options(),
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
                'key'         => 'delivery_status',
                'label'       => 'Trạng thái giao hàng',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    OrderDeliveryStatus::options(),
                ),
            ],
            [
                'key'         => 'payment_status',
                'label'       => 'Thanh toán',
                'type'        => 'select',
                'placeholder' => '-',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    OrderPaymentStatus::options(),
                ),
            ],
            [
                'key'         => 'order_type',
                'label'       => 'Loại đơn',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => array_map(
                    static fn (array $opt): array => ['title' => $opt['label'], 'value' => $opt['value']],
                    OrderType::options(),
                ),
            ],
            [
                'key'         => 'is_urgent',
                'label'       => 'Mức ưu tiên',
                'type'        => 'select',
                'placeholder' => 'Tất cả',
                'options'     => [
                    ['title' => 'Đơn gấp', 'value' => '1'],
                    ['title' => 'Đơn thường', 'value' => '0'],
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
            ['key' => 'order_code', 'title' => 'Mã đơn', 'sortable' => true, 'default_visible' => true, 'locked' => true],
            ['key' => 'customer_name', 'title' => 'Khách hàng', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'expected_delivery_at', 'title' => 'Ngày dự kiến giao', 'sortable' => true, 'default_visible' => true, 'locked' => false],
            ['key' => 'status', 'title' => 'Trạng thái', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'payment_status', 'title' => 'Thanh toán', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'delivery_status', 'title' => 'Giao hàng', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'shipping_method_name', 'title' => 'Phương thức vận chuyển', 'sortable' => false, 'default_visible' => false, 'locked' => false],
            ['key' => 'created_at', 'title' => 'Ngày tạo', 'sortable' => true, 'default_visible' => false, 'locked' => false],
            ['key' => 'total_amount', 'title' => 'Tổng tiền', 'sortable' => false, 'default_visible' => true, 'locked' => false],
            ['key' => 'actions', 'title' => 'Thao tác', 'sortable' => false, 'align' => 'end', 'default_visible' => true, 'locked' => true],
        ];
    }

    public function applyFilters(Builder $query, Request $request): Builder
    {
        return TableFilterApplier::apply($query, $request, [
            ['key' => 'status', 'column' => 'status', 'operator' => 'eq'],
            ['key' => 'customer_id', 'column' => 'customer_id', 'operator' => 'int'],
            ['key' => 'shipping_method', 'column' => 'shipping_method', 'operator' => 'eq'],
            [
                'key'      => 'delivery_status',
                'callback' => static function (Builder $q, mixed $val): void {
                    $status = trim((string) $val);
                    if ($status === '' || $status === 'all') {
                        return;
                    }

                    if (interface_exists(OrderDeliveryWorkflowContract::class) && app()->bound(OrderDeliveryWorkflowContract::class)) {
                        /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
                        $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
                        $deliveryWorkflow->applyDeliveryStatusFilter($q, $status);

                        return;
                    }

                    match ($status) {
                        OrderDeliveryStatus::NotDelivered->value => $q,
                        default                                  => $q->whereRaw('1 = 0'),
                    };
                },
            ],
            [
                'key'      => 'payment_status',
                'callback' => static function (Builder $q, mixed $val): void {
                    $status = trim((string) $val);
                    if ($status === '' || $status === 'all') {
                        return;
                    }

                    if (interface_exists(PaymentLedgerGuardContract::class) && app()->bound(PaymentLedgerGuardContract::class)) {
                        /** @var PaymentLedgerGuardContract $paymentLedger */
                        $paymentLedger = app(PaymentLedgerGuardContract::class);
                        $paymentLedger->applyPaymentStatusFilter($q, $status);

                        return;
                    }

                    $q->where('orders.payment_status', $status);
                },
            ],
            [
                'key'      => 'metric_filter',
                'callback' => static function (Builder $q, mixed $val): void {
                    $metric = trim((string) $val);
                    $completed = OrderStatus::Completed->value;

                    if ($metric === 'completed_undelivered') {
                        $q->where('orders.status', $completed);

                        if (interface_exists(OrderDeliveryWorkflowContract::class) && app()->bound(OrderDeliveryWorkflowContract::class)) {
                            /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
                            $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
                            $deliveredSub = $q->getModel()->newQuery()
                                ->select('orders.id')
                                ->where('orders.status', $completed);
                            $deliveryWorkflow->applyDeliveryStatusFilter($deliveredSub, OrderDeliveryStatus::Delivered->value);

                            $q->whereNotIn('orders.id', $deliveredSub);
                        }

                        return;
                    }

                    if ($metric === 'completed_unpaid') {
                        $q->where('orders.status', $completed);

                        if (interface_exists(PaymentLedgerGuardContract::class) && app()->bound(PaymentLedgerGuardContract::class)) {
                            /** @var PaymentLedgerGuardContract $paymentLedger */
                            $paymentLedger = app(PaymentLedgerGuardContract::class);
                            $paidSub = $q->getModel()->newQuery()
                                ->select('orders.id')
                                ->where('orders.status', $completed);
                            $paymentLedger->applyPaymentStatusFilter($paidSub, OrderPaymentStatus::Paid->value);

                            $q->whereNotIn('orders.id', $paidSub);

                            return;
                        }

                        $q->where('orders.payment_status', '!=', OrderPaymentStatus::Paid->value);
                    }
                },
            ],
            ['key' => 'order_type', 'column' => 'order_type', 'operator' => 'eq'],
            ['key' => 'is_urgent', 'column' => 'is_urgent', 'operator' => 'boolean'],
            ['key' => 'source', 'column' => 'source', 'operator' => 'eq'],
            ['key' => 'created_from', 'column' => 'created_at', 'operator' => 'date_gte'],
            ['key' => 'created_to', 'column' => 'created_at', 'operator' => 'date_lte'],
        ]);
    }
}
