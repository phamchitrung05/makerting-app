<?php

namespace Modules\Shipping\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Events\OrderDelivered;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderCustomerNotice;
use Modules\Order\Services\OrderService;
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
 * CHỨC NĂNG FILE: Feature test kiểm chứng phát Domain Event `OrderDelivered` từ module `Shipping`.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Phiếu `direct_order` chuyển sang `delivered` phát `OrderDelivered` đúng 1 lần.
 * - Cập nhật lại phiếu đã `delivered` (đổi trạng thái lặp lại hoặc sửa thông tin phiếu) không phát thêm.
 * - Phiếu `consignment_dispatch` chuyển sang `delivered` không phát `OrderDelivered`.
 * - Luồng tích hợp thật với listener của `Order`: thay thế tin `completed` thành `superseded` và lên lịch `delivered`.
 * =====================================================================
 */
class ShipmentOrderDeliveredEventTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Khởi tạo quyền `order.*`, `customer_stock.*` và `shipping.*` trước mỗi test.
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
            'customer_stock.view',
            'customer_stock.manage',
            'shipping.view',
            'shipping.create',
            'shipping.update',
            'shipping.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * CHỨC NĂNG: Tạo user quản trị có đủ quyền thao tác Order, CustomerStock và Shipping.
     */
    private function createAdminUser(): User
    {
        $user = User::query()->create([
            'name'      => 'Shipping Event Admin',
            'email'     => 'ship-event-' . uniqid() . '@example.com',
            'password'  => Hash::make('password123'),
            'is_active' => true,
        ]);

        $user->givePermissionTo([
            'order.view',
            'order.create',
            'order.update',
            'order.manage',
            'customer_stock.view',
            'customer_stock.manage',
            'shipping.view',
            'shipping.create',
            'shipping.update',
            'shipping.manage',
        ]);

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo nhanh đơn hàng đã hoàn thành (lấy 1 lần hoặc ký gửi) qua API Order.
     *
     * @return array{customer: Customer, order: Order, stock: ?CustomerStock}
     */
    private function seedCompletedOrder(
        User $user,
        string $orderType = OrderType::OneTime->value,
        ?int $conversationId = null,
    ): array {
        $customer = Customer::query()->create([
            'name'      => 'Khách Giao Hàng ' . uniqid(),
            'phone'     => '0908111222',
            'address'   => '45 Nguyễn Huệ, Q1, TP.HCM',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Hộp giấy Kraft',
            'slug'      => 'hop-giay-kraft-' . uniqid(),
            'sku'       => 'KRAFT-' . strtoupper(uniqid()),
            'price'     => 5000,
            'stock_qty' => 10000,
            'status'    => ProductStatus::Active->value,
        ]);

        $initialStatus = $conversationId !== null
            ? OrderStatus::Processing->value
            : OrderStatus::Completed->value;

        $res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id'    => $customer->id,
            'order_type'     => $orderType,
            'status'         => $initialStatus,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'unpaid',
            'items'          => [
                [
                    'product_id' => $product->id,
                    'quantity'   => 100,
                    'unit_price' => 5000,
                ],
            ],
        ])->assertCreated();

        $orderId = (int) $res->json('data.id');
        $order = Order::query()->findOrFail($orderId);

        if ($conversationId !== null) {
            $order->update(['conversation_id' => $conversationId]);
            $order = app(OrderService::class)->updateStatus($order->fresh(), [
                'status' => OrderStatus::Completed->value,
            ]);
        }

        $stock = CustomerStock::query()->where('order_id', $orderId)->first();

        return [
            'customer' => $customer,
            'order'    => $order,
            'stock'    => $stock,
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm chứng `direct_order` sang `delivered` phát `OrderDelivered` đúng 1 lần,
     * cập nhật lại không phát thêm, và `consignment_dispatch` không phát sự kiện.
     */
    public function test_direct_order_dispatches_order_delivered_once_and_consignment_does_not_dispatch(): void
    {
        $admin = $this->createAdminUser();
        $directSeed = $this->seedCompletedOrder($admin, OrderType::OneTime->value);
        $consignmentSeed = $this->seedCompletedOrder($admin, OrderType::Consignment->value);

        Event::fake([OrderDelivered::class]);

        // 1. Tạo phiếu direct_order ở trạng thái pending -> chưa phát OrderDelivered
        $createPendingRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'order_id'        => $directSeed['order']->id,
            'shipping_method' => ShippingMethod::Express->value,
            'status'          => ShipmentStatus::Pending->value,
            'items'           => [
                [
                    'order_id'     => $directSeed['order']->id,
                    'product_name' => 'Hộp giấy Kraft',
                    'quantity'     => 100,
                    'unit'         => 'cái',
                ],
            ],
        ])->assertCreated();

        $shipmentId = (int) $createPendingRes->json('data.id');
        Event::assertNotDispatched(OrderDelivered::class);

        // 2. Chuyển sang delivered lần đầu -> phát OrderDelivered đúng 1 lần
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/shipping/shipments/{$shipmentId}/status", [
                'status'        => ShipmentStatus::Delivered->value,
                'tracking_code' => 'EXP-001',
            ])
            ->assertOk();

        Event::assertDispatchedTimes(OrderDelivered::class, 1);
        Event::assertDispatched(
            OrderDelivered::class,
            fn (OrderDelivered $event): bool => $event->orderId === $directSeed['order']->id
                && $event->triggeredByUserId === $admin->id,
        );

        // 3. Gọi lại chuyển trạng thái delivered hoặc PUT cập nhật phiếu đã delivered -> KHÔNG phát thêm
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/shipping/shipments/{$shipmentId}/status", [
                'status' => ShipmentStatus::Delivered->value,
            ])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/shipping/shipments/{$shipmentId}", [
                'tracking_code' => 'EXP-001-UPDATED',
                'status'        => ShipmentStatus::Delivered->value,
                'items'         => [
                    [
                        'order_id'     => $directSeed['order']->id,
                        'product_name' => 'Hộp giấy Kraft',
                        'quantity'     => 100,
                        'unit'         => 'cái',
                    ],
                ],
            ])
            ->assertOk();

        Event::assertDispatchedTimes(OrderDelivered::class, 1);

        // 4. Phiếu ký gửi (consignment_dispatch) chuyển sang delivered -> KHÔNG phát OrderDelivered
        $stock = $consignmentSeed['stock'];
        $this->assertNotNull($stock);

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $consignmentSeed['customer']->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                [
                    'customer_stock_id' => $stock->id,
                    'quantity'          => 50,
                ],
            ],
        ])->assertCreated();

        Event::assertDispatchedTimes(OrderDelivered::class, 1);
    }

    /**
     * CHỨC NĂNG: Kiểm chứng tích hợp end-to-end khi phiếu `direct_order` sang `delivered`
     * tự động chuyển tin `completed` thành `superseded` và lên lịch tin `delivered`.
     */
    public function test_delivering_direct_order_shipment_schedules_delivered_customer_notice(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedCompletedOrder($admin, OrderType::OneTime->value, 888);
        $order = $seeded['order'];

        $this->assertDatabaseHas('order_customer_notices', [
            'order_id' => $order->id,
            'type'     => OrderNoticeType::Completed->value,
            'status'   => OrderNoticeStatus::Scheduled->value,
        ]);

        $createRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'order_id'        => $order->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'status'          => ShipmentStatus::Pending->value,
            'items'           => [
                [
                    'order_id'     => $order->id,
                    'product_name' => 'Hộp giấy Kraft',
                    'quantity'     => 100,
                    'unit'         => 'cái',
                ],
            ],
        ])->assertCreated();

        $shipmentId = (int) $createRes->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/shipping/shipments/{$shipmentId}/status", [
                'status' => ShipmentStatus::Delivered->value,
            ])
            ->assertOk();

        $completedNotice = OrderCustomerNotice::query()
            ->where('order_id', $order->id)
            ->where('type', OrderNoticeType::Completed->value)
            ->firstOrFail();
        $deliveredNotice = OrderCustomerNotice::query()
            ->where('order_id', $order->id)
            ->where('type', OrderNoticeType::Delivered->value)
            ->firstOrFail();

        $this->assertSame(OrderNoticeStatus::Superseded->value, $completedNotice->status);
        $this->assertSame(OrderNoticeStatus::Scheduled->value, $deliveredNotice->status);
        $this->assertSame(888, $deliveredNotice->conversation_id);
    }
}
