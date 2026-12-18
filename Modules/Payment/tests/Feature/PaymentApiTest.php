<?php

namespace Modules\Payment\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Order\Contracts\PaymentLedgerGuardContract;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test toàn diện cho Giai đoạn 3 (`Modules/Payment`).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ luồng nghiệp vụ Thanh toán nhiều đợt & Đối soát:
 * - Schema `payments`, quyền `payment.*`, slot `payment.receipts` và binding
 *   `PaymentLedgerGuardContract`.
 * - Đặt cọc nhiều đợt, chờ đối soát (`pending` không cộng vào thực thu), xác nhận
 *   (`confirmed`) gắn `shipment_id` COD, tự động nhảy `orders.paid_amount` &
 *   `orders.payment_status` (`unpaid` -> `partial` -> `paid`).
 * - Hoàn tiền (`refund`), chặn hoàn vượt số đã thu xác nhận (422), hủy/xóa phiếu
 *   thu tự động tính lại công nợ đơn hàng và bảo vệ `OrderService::update()` không
 *   ghi đè lệch `paid_amount` khi đơn đã dùng sổ thanh toán.
 * - Kiểm tra `lookup-orders`, `lookup-shipments`, `summary_counts` và phân quyền `403`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP API Sanctum tới `/api/v1/admin/payment/payments` & `/order/orders` & `/shipping/shipments`.
 * - OUTPUT: Toàn bộ assertion pass trên SQLite in-memory.
 * =====================================================================
 */
class PaymentApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo quyền `order.*`, `shipping.*` và `payment.*` trước mỗi test.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo Permission guard `admin` và xóa cache Spatie.
     * =====================================================================
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'order.view',
            'order.create',
            'order.update',
            'order.manage',
            'shipping.view',
            'shipping.create',
            'shipping.update',
            'shipping.manage',
            'payment.view',
            'payment.create',
            'payment.update',
            'payment.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo user quản trị mẫu kèm danh sách quyền chỉ định.
     * =====================================================================
     *
     * INPUT: array $permissions.
     * OUTPUT: User.
     * SIDE EFFECT: Ghi bản ghi vào `users`.
     * =====================================================================
     */
    private function createAdminUser(array $permissions = [
        'order.view',
        'order.create',
        'order.update',
        'order.manage',
        'shipping.view',
        'shipping.create',
        'shipping.update',
        'shipping.manage',
        'payment.view',
        'payment.create',
        'payment.update',
        'payment.manage',
    ]): User {
        $user = User::query()->create([
            'name'      => 'Payment Admin',
            'email'     => 'payment-' . uniqid() . '@example.com',
            'password'  => Hash::make('password123'),
            'is_active' => true,
        ]);

        if ($permissions !== []) {
            $user->givePermissionTo($permissions);
        }

        return $user;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo nhanh một đơn hàng tổng tiền 1.000.000 ₫ (`unpaid`).
     * =====================================================================
     *
     * INPUT: User $user, float $unitPrice, int $qty.
     * OUTPUT: array{customer: Customer, order: Order}.
     * SIDE EFFECT: Tạo `Customer`, `Product` và `Order` qua API Order.
     * =====================================================================
     */
    private function seedOrder(User $user, float $unitPrice = 10000, int $qty = 100): array
    {
        $customer = Customer::query()->create([
            'name'      => 'Công ty Bao Bì Xanh',
            'phone'     => '0908111222',
            'address'   => '45 Nguyễn Huệ, Q1',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Hộp giấy Kraft cao cấp',
            'slug'      => 'hop-giay-kraft-' . uniqid(),
            'sku'       => 'BOX-' . strtoupper(uniqid()),
            'price'     => $unitPrice,
            'stock_qty' => 50000,
            'status'    => ProductStatus::Active->value,
        ]);

        $res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id'    => $customer->id,
            'order_type'     => OrderType::OneTime->value,
            'status'         => OrderStatus::Completed->value,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'unpaid',
            'paid_amount'    => 0,
            'items'          => [
                [
                    'product_id' => $product->id,
                    'quantity'   => $qty,
                    'unit_price' => $unitPrice,
                ],
            ],
        ]);

        $res->assertCreated();
        $order = Order::query()->findOrFail((int) $res->json('data.id'));

        return [
            'customer' => $customer,
            'order'    => $order,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra bảng `payments`, quyền `payment.*`, media slot và binding contract.
     * =====================================================================
     */
    public function test_schema_permissions_media_slot_and_contract_are_registered(): void
    {
        $this->assertTrue(Schema::hasTable('payments'));
        $this->assertTrue(Schema::hasColumns('payments', [
            'payment_code',
            'order_id',
            'customer_id',
            'shipment_id',
            'transaction_type',
            'method',
            'amount',
            'status',
            'reference_code',
            'paid_at',
            'created_by',
            'confirmed_by',
        ]));

        /** @var PermissionRegistry $permRegistry */
        $permRegistry = app(PermissionRegistry::class);
        $registered = $permRegistry->all();
        $this->assertArrayHasKey('payment', $registered);
        $paymentPerms = $registered['payment']['permissions'] ?? [];
        $this->assertArrayHasKey('payment.view', $paymentPerms);
        $this->assertArrayHasKey('payment.create', $paymentPerms);
        $this->assertArrayHasKey('payment.update', $paymentPerms);
        $this->assertArrayHasKey('payment.manage', $paymentPerms);

        /** @var MediaSlotRegistry $slotRegistry */
        $slotRegistry = app(MediaSlotRegistry::class);
        $this->assertTrue($slotRegistry->has('payment.receipts'));

        $this->assertTrue(app()->bound(PaymentLedgerGuardContract::class));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đặt cọc nhiều đợt, chờ đối soát, xác nhận gắn COD shipment & bảo vệ Order.
     * =====================================================================
     */
    public function test_multi_batch_deposit_and_cod_confirmation_sync_order_payment_status(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedOrder($admin, 10000, 100);
        /** @var Order $order */
        $order = $seeded['order'];
        $this->assertEquals(1000000.0, (float) $order->total_amount);
        $this->assertSame(OrderPaymentStatus::Unpaid->value, $order->payment_status);

        // Tạo 1 đợt giao hàng để gắn thu tiền COD
        $shipRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'order_id'        => $order->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'status'          => ShipmentStatus::Pending->value,
            'items'           => [
                ['order_id' => $order->id, 'product_name' => 'Hộp giấy Kraft cao cấp', 'quantity' => 100],
            ],
        ])->assertCreated();
        $shipmentId = (int) $shipRes->json('data.id');
        $shipmentCode = (string) $shipRes->json('data.shipment_code');

        $expectedPayPrefix = 'PAY-' . now()->format('dmy') . '-';

        // Đợt 1: Đặt cọc chuyển khoản 300.000 đã xác nhận -> Order chuyển `partial`, paid = 300.000
        $pay1Res = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::BankTransfer->value,
            'amount'           => 300000,
            'status'           => PaymentStatus::Confirmed->value,
            'reference_code'   => 'FT-DEPOSIT-01',
            'note'             => 'Đặt cọc 30%',
        ])->assertCreated()
            ->assertJsonPath('data.payment_code', $expectedPayPrefix . '001')
            ->assertJsonPath('data.order_paid_amount', 300000)
            ->assertJsonPath('data.order_payment_status', OrderPaymentStatus::Partial->value);

        $order->refresh();
        $this->assertEquals(300000.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Partial->value, $order->payment_status);

        // Đợt 2: Thu hộ COD 700.000 gắn với shipment ở trạng thái `pending` -> CHƯA cộng vào paid_amount
        $pay2Res = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'shipment_id'      => $shipmentId,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::Cod->value,
            'amount'           => 700000,
            'status'           => PaymentStatus::Pending->value,
            'note'             => 'Chờ đối soát COD',
        ])->assertCreated()
            ->assertJsonPath('data.payment_code', $expectedPayPrefix . '002')
            ->assertJsonPath('data.shipment_code', $shipmentCode)
            ->assertJsonPath('data.order_paid_amount', 300000);

        $pay2Id = (int) $pay2Res->json('data.id');
        $order->refresh();
        $this->assertEquals(300000.0, (float) $order->paid_amount);

        // Xác nhận Đợt 2 -> Order tự nhảy paid_amount = 1.000.000 & payment_status = paid
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/payment/payments/{$pay2Id}/status", [
            'status' => PaymentStatus::Confirmed->value,
            'note'   => 'Đã nhận tiền đối soát COD',
        ])->assertOk()
            ->assertJsonPath('data.order_paid_amount', 1000000)
            ->assertJsonPath('data.order_payment_status', OrderPaymentStatus::Paid->value);

        $order->refresh();
        $this->assertEquals(1000000.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Paid->value, $order->payment_status);

        // Đơn đã Hoàn thành khóa chỉnh sửa PUT -> 422, và dù cột `orders.paid_amount`/`payment_status` có lệch thì Order vẫn đọc đúng từ Payment
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/order/orders/{$order->id}", [
            'note'           => 'Cập nhật ghi chú sau thu tiền',
            'paid_amount'    => 10000,
            'payment_status' => OrderPaymentStatus::Partial->value,
        ])->assertStatus(422);

        $order->update(['paid_amount' => 10000, 'payment_status' => OrderPaymentStatus::Partial->value]);

        $this->actingAs($admin, 'sanctum')->getJson("/api/v1/admin/order/orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.paid_amount', 1000000)
            ->assertJsonPath('data.payment_status', OrderPaymentStatus::Paid->value);

        $this->actingAs($admin, 'sanctum')->getJson('/api/v1/admin/order/orders?payment_status=paid')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $order->id);

        $this->assertNotNull($pay1Res->json('data.id'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra hoàn tiền (`refund`), chặn hoàn vượt mức (422), hủy & xóa phiếu thu tính lại công nợ.
     * =====================================================================
     */
    public function test_refund_cancel_and_delete_recalculate_order_debt_and_enforce_over_refund_guard(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedOrder($admin, 10000, 100);
        /** @var Order $order */
        $order = $seeded['order'];

        // Thu đủ 1.000.000 qua 2 lần (400k + 600k)
        $p1 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::Cash->value,
            'amount'           => 400000,
            'status'           => PaymentStatus::Confirmed->value,
        ])->assertCreated();

        $p2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::BankTransfer->value,
            'amount'           => 600000,
            'status'           => PaymentStatus::Confirmed->value,
        ])->assertCreated();

        $order->refresh();
        $this->assertEquals(1000000.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Paid->value, $order->payment_status);

        // Chặn hoàn tiền 1.100.000 > 1.000.000 -> 422
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'transaction_type' => PaymentTransactionType::Refund->value,
            'method'           => PaymentMethod::BankTransfer->value,
            'amount'           => 1100000,
            'status'           => PaymentStatus::Confirmed->value,
        ])->assertStatus(422);

        // Hoàn tiền hợp lệ 250.000 -> paid_amount = 750.000, payment_status = partial
        $refundRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'transaction_type' => PaymentTransactionType::Refund->value,
            'method'           => PaymentMethod::BankTransfer->value,
            'amount'           => 250000,
            'status'           => PaymentStatus::Confirmed->value,
            'note'             => 'Giảm trừ hàng lỗi nhẹ',
        ])->assertCreated();

        $order->refresh();
        $this->assertEquals(750000.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Partial->value, $order->payment_status);

        // Xóa mềm phiếu thu #2 (600.000) -> thực thu còn 400.000 - 250.000 = 150.000 (partial)
        $p2Id = (int) $p2->json('data.id');
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/admin/payment/payments/{$p2Id}")
            ->assertOk();

        $order->refresh();
        $this->assertEquals(150000.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Partial->value, $order->payment_status);
        $this->assertSoftDeleted('payments', ['id' => $p2Id]);

        // Chặn tạo phiếu thanh toán nếu đơn chưa Hoàn thành -> 422
        $draftOrderRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id' => $seeded['customer']->id,
            'status'      => OrderStatus::Processing->value,
            'items'       => [['product_name' => 'Sản phẩm test chưa xong', 'quantity' => 1, 'unit_price' => 50000]],
        ])->assertCreated();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => (int) $draftOrderRes->json('data.id'),
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::Cash->value,
            'amount'           => 50000,
            'status'           => PaymentStatus::Confirmed->value,
        ])->assertStatus(422);

        // Chặn trạng thái `cancelled` không còn hợp lệ -> 422
        $p1Id = (int) $p1->json('data.id');
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/payment/payments/{$p1Id}/status", [
            'status' => 'cancelled',
        ])->assertStatus(422);

        // Xóa phiếu thu #1 (400.000) -> net_paid = 0 và có refund 250k -> payment_status = refunded
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/admin/payment/payments/{$p1Id}")
            ->assertOk();

        $order->refresh();
        $this->assertEquals(0.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Refunded->value, $order->payment_status);

        // Xóa luôn phiếu hoàn tiền -> không còn thu/chi xác nhận nào -> payment_status về lại unpaid
        $refundId = (int) $refundRes->json('data.id');
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/admin/payment/payments/{$refundId}")
            ->assertOk();

        $order->refresh();
        $this->assertEquals(0.0, (float) $order->paid_amount);
        $this->assertSame(OrderPaymentStatus::Unpaid->value, $order->payment_status);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra lookup orders/shipments, summary_counts và phân quyền `403`.
     * =====================================================================
     */
    public function test_lookups_summary_counts_and_permissions(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedOrder($admin, 50000, 10);
        $order = $seeded['order'];

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $order->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::BankTransfer->value,
            'amount'           => 200000,
            'status'           => PaymentStatus::Confirmed->value,
        ])->assertCreated();

        // Kiểm tra index + summary_counts
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/payment/payments?order_id={$order->id}")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.summary_counts.net_collected', 200000);

        // Kiểm tra lookup-orders trả remaining_amount chính xác = 300.000
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/payment/payments/lookup-orders?q={$order->order_code}")
            ->assertOk()
            ->assertJsonPath('data.items.0.remaining_amount', 300000);

        // Kiểm tra phân quyền 403 với user chỉ có `payment.view`
        $viewerOnly = $this->createAdminUser(['payment.view']);
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/payment/payments')
            ->assertOk();

        $this->actingAs($viewerOnly, 'sanctum')
            ->postJson('/api/v1/admin/payment/payments', [
                'order_id'         => $order->id,
                'transaction_type' => PaymentTransactionType::Payment->value,
                'method'           => PaymentMethod::Cash->value,
                'amount'           => 100000,
            ])
            ->assertStatus(403);
    }
}
