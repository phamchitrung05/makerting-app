<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh thứ tự ưu tiên mặc định 5 tầng
 * và sắp xếp theo ngày giao hàng gần nhất trên `GET /api/v1/admin/order/orders`.
 * =====================================================================
 */
class OrderPrioritySortTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'order.view', 'guard_name' => 'admin']);
    }

    private function admin(): User
    {
        $user = User::query()->create([
            'name'     => 'Sort Admin',
            'email'    => 'sort-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo(['order.view']);

        return $user;
    }

    private function makeOrder(Customer $customer, array $attrs): Order
    {
        return Order::query()->create(array_merge([
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Pending->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'is_urgent'      => false,
            'subtotal'       => 100000,
            'total_amount'   => 100000,
        ], $attrs));
    }

    public function test_default_sort_orders_five_buckets_and_nearest_delivery_date_within_each_bucket(): void
    {
        $admin = $this->admin();
        $customer = Customer::query()->create([
            'name'      => 'Khách Kiểm Thứ Tự',
            'phone'     => '0901234567',
            'is_active' => true,
        ]);

        // Tạo cố ý lộn xộn thứ tự ID để chứng minh không phụ thuộc thứ tự insert.
        // 4. Đã hủy (cuối bảng)
        $this->makeOrder($customer, [
            'order_code'           => 'CANCEL-25',
            'status'               => OrderStatus::Cancelled->value,
            'is_urgent'            => true,
            'expected_delivery_at' => '2026-12-25 08:00:00',
        ]);
        $this->makeOrder($customer, [
            'order_code'           => 'CANCEL-23',
            'status'               => OrderStatus::Cancelled->value,
            'expected_delivery_at' => '2026-12-23 08:00:00',
        ]);

        // 3. Hoàn thành, đã thanh toán đủ VÀ đã giao đủ
        $closed26 = $this->makeOrder($customer, [
            'order_code'           => 'CLOSED-26',
            'status'               => OrderStatus::Completed->value,
            'payment_status'       => OrderPaymentStatus::Paid->value,
            'paid_amount'          => 100000,
            'expected_delivery_at' => '2026-12-26 08:00:00',
        ]);
        $closed24 = $this->makeOrder($customer, [
            'order_code'           => 'CLOSED-24',
            'status'               => OrderStatus::Completed->value,
            'payment_status'       => OrderPaymentStatus::Paid->value,
            'paid_amount'          => 100000,
            'expected_delivery_at' => '2026-12-24 08:00:00',
        ]);

        foreach ([$closed26, $closed24] as $idx => $order) {
            Payment::query()->create([
                'payment_code'     => "PAY-CL-{$idx}",
                'order_id'         => $order->id,
                'customer_id'      => $customer->id,
                'transaction_type' => PaymentTransactionType::Payment->value,
                'method'           => PaymentMethod::Cash->value,
                'status'           => PaymentStatus::Confirmed->value,
                'amount'           => 100000,
                'paid_at'          => now(),
            ]);
            Shipment::query()->create([
                'shipment_code'   => "SHIP-CL-{$idx}",
                'customer_id'     => $customer->id,
                'order_id'        => $order->id,
                'shipment_type'   => ShipmentType::DirectOrder->value,
                'shipping_method' => ShippingMethod::Pickup->value,
                'status'          => ShipmentStatus::Delivered->value,
                'shipping_fee'    => 0,
            ]);
        }

        // 2. Hoàn thành nhưng chưa thanh toán / chưa giao hàng (kể cả đã trả tiền nhưng chưa giao, hoặc đánh dấu urgent)
        $this->makeOrder($customer, [
            'order_code'           => 'OPEN-COMP-25',
            'status'               => OrderStatus::Completed->value,
            'payment_status'       => OrderPaymentStatus::Unpaid->value,
            'expected_delivery_at' => '2026-12-25 08:00:00',
        ]);
        $openPaidNoShip = $this->makeOrder($customer, [
            'order_code'           => 'OPEN-COMP-PAID-NOSHIP-23',
            'status'               => OrderStatus::Completed->value,
            'is_urgent'            => true,
            'payment_status'       => OrderPaymentStatus::Paid->value,
            'paid_amount'          => 100000,
            'expected_delivery_at' => '2026-12-23 08:00:00',
        ]);
        Payment::query()->create([
            'payment_code'     => 'PAY-OPEN-1',
            'order_id'         => $openPaidNoShip->id,
            'customer_id'      => $customer->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::Cash->value,
            'status'           => PaymentStatus::Confirmed->value,
            'amount'           => 100000,
            'paid_at'          => now(),
        ]);

        // 1. Đơn mới tạo / đang xử lý (không gấp)
        $this->makeOrder($customer, [
            'order_code'           => 'NEW-NULL',
            'status'               => OrderStatus::Pending->value,
            'expected_delivery_at' => null,
        ]);
        $this->makeOrder($customer, [
            'order_code'           => 'NEW-26',
            'status'               => OrderStatus::Processing->value,
            'expected_delivery_at' => '2026-12-26 08:00:00',
        ]);
        $this->makeOrder($customer, [
            'order_code'           => 'NEW-24',
            'status'               => OrderStatus::Pending->value,
            'expected_delivery_at' => '2026-12-24 08:00:00',
        ]);
        $this->makeOrder($customer, [
            'order_code'           => 'NEW-23',
            'status'               => OrderStatus::Pending->value,
            'expected_delivery_at' => '2026-12-23 08:00:00',
        ]);

        // 0. Đơn gấp (đang hoạt động — trên cùng)
        $this->makeOrder($customer, [
            'order_code'           => 'URGENT-NULL',
            'status'               => OrderStatus::Pending->value,
            'is_urgent'            => true,
            'expected_delivery_at' => null,
        ]);
        $this->makeOrder($customer, [
            'order_code'           => 'URGENT-25',
            'status'               => OrderStatus::Processing->value,
            'is_urgent'            => true,
            'expected_delivery_at' => '2026-12-25 08:00:00',
        ]);
        $this->makeOrder($customer, [
            'order_code'           => 'URGENT-23',
            'status'               => OrderStatus::Pending->value,
            'is_urgent'            => true,
            'expected_delivery_at' => '2026-12-23 08:00:00',
        ]);

        $res = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?itemsPerPage=50')
            ->assertOk();

        $codes = collect($res->json('data.items'))->pluck('order_code')->all();

        $this->assertSame([
            // 0. Đơn gấp (ngày giao gần trước, NULL cuối)
            'URGENT-23',
            'URGENT-25',
            'URGENT-NULL',
            // 1. Đơn mới / đang xử lý
            'NEW-23',
            'NEW-24',
            'NEW-26',
            'NEW-NULL',
            // 2. Hoàn thành chưa hoàn tất TT/giao hàng
            'OPEN-COMP-PAID-NOSHIP-23',
            'OPEN-COMP-25',
            // 3. Hoàn thành, đã TT & đã giao
            'CLOSED-24',
            'CLOSED-26',
            // 4. Đã hủy (cuối cùng)
            'CANCEL-23',
            'CANCEL-25',
        ], $codes);
    }
}
