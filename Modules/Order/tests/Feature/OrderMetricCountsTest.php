<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Models\Shipment;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test 4 chỉ số Metric trên đầu trang `OrderList`
 * (`pending`, `processing`, `completed_undelivered`, `completed_unpaid`,
 * `completed_unpaid_amount`) và bộ lọc nhanh `metric_filter`.
 * =====================================================================
 */
class OrderMetricCountsTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $perms = ['order.view', 'order.create', 'order.update', 'order.manage'];
        foreach ($perms as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }

        $user = User::query()->create([
            'name'     => 'Metric Admin',
            'email'    => 'order-metric-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo($perms);

        return $user;
    }

    private function createOrder(string $code, string $status, float $total, string $paymentStatus = 'unpaid', float $paid = 0): Order
    {
        return Order::query()->create([
            'order_code'     => $code,
            'status'         => $status,
            'payment_status' => $paymentStatus,
            'subtotal'       => $total,
            'total_amount'   => $total,
            'paid_amount'    => $paid,
        ]);
    }

    public function test_order_list_returns_accurate_metric_counts_and_applies_metric_filter(): void
    {
        Sanctum::actingAs($this->adminUser());

        // 1 đơn mới, 1 đơn đang xử lý
        $this->createOrder('ORD-M-001', OrderStatus::Pending->value, 100000);
        $this->createOrder('ORD-M-002', OrderStatus::Processing->value, 200000);

        // 1 đơn completed đã giao & đã thu đủ qua Payment -> KHÔNG nằm trong chưa giao / chưa thanh toán
        $doneOrder = $this->createOrder('ORD-M-003', OrderStatus::Completed->value, 500000, OrderPaymentStatus::Unpaid->value, 0);
        Shipment::query()->create([
            'shipment_code' => 'SHP-M-003',
            'order_id'      => $doneOrder->id,
            'status'        => ShipmentStatus::Delivered->value,
        ]);
        Payment::query()->create([
            'payment_code'     => 'PAY-M-003',
            'order_id'         => $doneOrder->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'payment_method'   => 'bank_transfer',
            'amount'           => 500000,
            'status'           => PaymentStatus::Confirmed->value,
        ]);

        // 1 đơn completed chưa giao & mới thu 100k / 400k (còn 300k)
        $partialOrder = $this->createOrder('ORD-M-004', OrderStatus::Completed->value, 400000, OrderPaymentStatus::Unpaid->value, 0);
        Shipment::query()->create([
            'shipment_code' => 'SHP-M-004',
            'order_id'      => $partialOrder->id,
            'status'        => ShipmentStatus::Pending->value,
        ]);
        Payment::query()->create([
            'payment_code'     => 'PAY-M-004',
            'order_id'         => $partialOrder->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'payment_method'   => 'cash',
            'amount'           => 100000,
            'status'           => PaymentStatus::Confirmed->value,
        ]);

        // 1 đơn completed chưa có phiếu giao & chưa thu (còn 250k)
        $unpaidOrder = $this->createOrder('ORD-M-005', OrderStatus::Completed->value, 250000);

        $res = $this->getJson('/api/v1/admin/order/orders')->assertOk();
        $counts = $res->json('data.status_counts');

        $this->assertSame(1, $counts['pending']);
        $this->assertSame(1, $counts['processing']);
        $this->assertSame(2, $counts['completed_undelivered']);
        $this->assertSame(2, $counts['completed_unpaid']);
        $this->assertSame(550000.0, (float) $counts['completed_unpaid_amount']);

        // Lọc nhanh hoàn thành chưa giao
        $undeliveredRes = $this->getJson('/api/v1/admin/order/orders?metric_filter=completed_undelivered')->assertOk();
        $undeliveredCodes = collect($undeliveredRes->json('data.items'))->pluck('order_code')->sort()->values()->all();
        $this->assertSame(['ORD-M-004', 'ORD-M-005'], $undeliveredCodes);

        // Lọc nhanh hoàn thành chưa thanh toán
        $unpaidRes = $this->getJson('/api/v1/admin/order/orders?metric_filter=completed_unpaid')->assertOk();
        $unpaidCodes = collect($unpaidRes->json('data.items'))->pluck('order_code')->sort()->values()->all();
        $this->assertSame(['ORD-M-004', 'ORD-M-005'], $unpaidCodes);
    }

    public function test_zero_amount_order_automatically_marks_paid_when_completed(): void
    {
        $service = app(\Modules\Order\Services\OrderService::class);

        // 1. Tạo trực tiếp đơn 0đ ở trạng thái completed -> tự động paid.
        $createdCompleted = $service->create([
            'order_code' => 'ORD-ZERO-001',
            'status'     => OrderStatus::Completed->value,
            'items'      => [
                ['product_name' => 'In lại tem', 'quantity' => 10, 'unit_price' => 0],
            ],
        ]);
        $this->assertSame(0.0, (float) $createdCompleted->total_amount);
        $this->assertSame(OrderPaymentStatus::Paid->value, $createdCompleted->payment_status);

        // 2. Tạo đơn 0đ pending -> chuyển sang completed -> tự động paid và không lọt KPI chưa thanh toán.
        $pendingZero = $service->create([
            'order_code' => 'ORD-ZERO-002',
            'status'     => OrderStatus::Pending->value,
            'items'      => [
                ['product_name' => 'In bù decal', 'quantity' => 5, 'unit_price' => 0],
            ],
        ]);
        $this->assertSame(OrderPaymentStatus::Unpaid->value, $pendingZero->payment_status);

        $completedZero = $service->updateStatus($pendingZero, ['status' => OrderStatus::Completed->value]);
        $this->assertSame(OrderPaymentStatus::Paid->value, $completedZero->payment_status);

        $counts = app(\Modules\Order\Services\OrderLookupService::class)->statusCounts();
        $this->assertSame(0, $counts['completed_unpaid']);
        $this->assertSame(0.0, (float) $counts['completed_unpaid_amount']);
    }
}
