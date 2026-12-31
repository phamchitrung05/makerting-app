<?php

namespace Modules\Shipping\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Identity\Models\User;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test kiểm chứng `OrderDeliveryWorkflowContract::directDeliveredAtByOrderIds()`
 * do `ShippingOrderWorkflowService` triển khai.
 * =====================================================================
 *
 * Kiểm chứng đầy đủ các trường hợp:
 * - Phiếu `direct_order` đã giao có `delivered_at` và trường hợp `delivered_at` null dùng `updated_at`.
 * - Phiếu đã giao nhưng bị chuyển về chưa giao (`pending`) không trả key.
 * - Phiếu đã xóa mềm (`deleted_at != null`) không trả key.
 * - Phiếu ký gửi (`consignment_dispatch`) ở trạng thái `delivered` không trả key.
 * - Một đơn có nhiều phiếu `direct_order` đã giao thì lấy thời điểm giao mới nhất.
 * - Mảng đầu vào rỗng hoặc không hợp lệ trả mảng rỗng.
 * =====================================================================
 */
class OrderDirectDeliveredAtTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo quyền `order.*`, `customer_stock.*` và `shipping.*` trước mỗi test.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo các quyền cần thiết trên guard `admin`.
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
     * =====================================================================
     * CHỨC NĂNG: Tạo user quản trị đủ quyền tạo đơn hàng và phiếu giao hàng.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: User.
     * SIDE EFFECT: Ghi bảng `users` và gắn quyền Spatie.
     * =====================================================================
     */
    private function createAdminUser(): User
    {
        $user = User::query()->create([
            'name'      => 'Shipping Direct Delivered Admin',
            'email'     => 'ship-direct-' . uniqid() . '@example.com',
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
     * =====================================================================
     * CHỨC NĂNG: Tạo nhanh đơn hàng đã hoàn thành (lấy 1 lần hoặc ký gửi) qua API Order.
     * =====================================================================
     * INPUT : User $user, string $orderType.
     * OUTPUT: array{customer: Customer, order: Order, stock: ?CustomerStock}.
     * SIDE EFFECT: Tạo bản ghi `customers`, `products`, `orders` (và `customer_stocks` nếu ký gửi).
     * =====================================================================
     *
     * @return array{customer: Customer, order: Order, stock: ?CustomerStock}
     */
    private function seedCompletedOrder(User $user, string $orderType = OrderType::OneTime->value): array
    {
        $customer = Customer::query()->create([
            'name'      => 'Khách Giao Trực Tiếp ' . uniqid(),
            'phone'     => '0908222333',
            'address'   => '12 Lê Lợi, Q1, TP.HCM',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Túi giấy in màu',
            'slug'      => 'tui-giay-in-mau-' . uniqid(),
            'sku'       => 'BAG-' . strtoupper(uniqid()),
            'price'     => 10000,
            'stock_qty' => 5000,
            'status'    => ProductStatus::Active->value,
        ]);

        $res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id'    => $customer->id,
            'order_type'     => $orderType,
            'status'         => OrderStatus::Completed->value,
            'payment_method' => 'bank_transfer',
            'payment_status' => 'unpaid',
            'items'          => [
                [
                    'product_id' => $product->id,
                    'quantity'   => 50,
                    'unit_price' => 10000,
                ],
            ],
        ])->assertCreated();

        $orderId = (int) $res->json('data.id');
        $order = Order::query()->findOrFail($orderId);
        $stock = CustomerStock::query()->where('order_id', $orderId)->first();

        return [
            'customer' => $customer,
            'order'    => $order,
            'stock'    => $stock,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo nhanh một phiếu giao `direct_order` qua API Shipping.
     * =====================================================================
     * INPUT : User $user, Order $order, string $status.
     * OUTPUT: Shipment.
     * SIDE EFFECT: Ghi bảng `shipments` và `shipment_items`.
     * =====================================================================
     */
    private function createDirectShipment(User $user, Order $order, string $status): Shipment
    {
        $res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'order_id'        => $order->id,
            'shipping_method' => ShippingMethod::Express->value,
            'status'          => $status,
            'items'           => [
                [
                    'order_id'     => $order->id,
                    'product_name' => 'Túi giấy in màu',
                    'quantity'     => 50,
                    'unit'         => 'cái',
                ],
            ],
        ])->assertCreated();

        return Shipment::query()->findOrFail((int) $res->json('data.id'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm chứng `directDeliveredAtByOrderIds()` với phiếu đã giao,
     * fallback `updated_at`, chuyển về chưa giao, xóa mềm, phiếu ký gửi, nhiều phiếu và mảng rỗng.
     * =====================================================================
     */
    public function test_direct_delivered_at_by_order_ids_handles_all_shipment_cases(): void
    {
        $admin = $this->createAdminUser();
        /** @var OrderDeliveryWorkflowContract $workflow */
        $workflow = app(OrderDeliveryWorkflowContract::class);

        // 0. Mảng rỗng hoặc toàn ID không hợp lệ -> trả mảng rỗng
        $this->assertSame([], $workflow->directDeliveredAtByOrderIds([]));
        $this->assertSame([], $workflow->directDeliveredAtByOrderIds([0, -5]));

        // 1. Đơn có phiếu `direct_order` đã giao (có `delivered_at`)
        $deliveredSeed = $this->seedCompletedOrder($admin, OrderType::OneTime->value);
        $deliveredShipment = $this->createDirectShipment($admin, $deliveredSeed['order'], ShipmentStatus::Delivered->value);
        $deliveredAt = Carbon::parse('2026-12-20 08:30:00', 'UTC');
        DB::table('shipments')->where('id', $deliveredShipment->id)->update([
            'delivered_at' => $deliveredAt->toDateTimeString(),
            'updated_at'   => '2026-12-21 09:00:00',
        ]);

        // 2. Đơn có phiếu `direct_order` đã giao nhưng `delivered_at` null -> dùng `updated_at`
        $fallbackSeed = $this->seedCompletedOrder($admin, OrderType::OneTime->value);
        $fallbackShipment = $this->createDirectShipment($admin, $fallbackSeed['order'], ShipmentStatus::Delivered->value);
        $fallbackUpdatedAt = Carbon::parse('2026-12-22 14:15:00', 'UTC');
        DB::table('shipments')->where('id', $fallbackShipment->id)->update([
            'delivered_at' => null,
            'updated_at'   => $fallbackUpdatedAt->toDateTimeString(),
        ]);

        // 3. Đơn có phiếu đã giao sau đó chuyển về chưa giao (`pending`) -> không trả key
        $revertedSeed = $this->seedCompletedOrder($admin, OrderType::OneTime->value);
        $revertedShipment = $this->createDirectShipment($admin, $revertedSeed['order'], ShipmentStatus::Delivered->value);
        DB::table('shipments')->where('id', $revertedShipment->id)->update([
            'status' => ShipmentStatus::Pending->value,
        ]);

        // 4. Đơn có phiếu đã giao nhưng bị xóa mềm -> không trả key
        $softDeletedSeed = $this->seedCompletedOrder($admin, OrderType::OneTime->value);
        $softDeletedShipment = $this->createDirectShipment($admin, $softDeletedSeed['order'], ShipmentStatus::Delivered->value);
        $softDeletedShipment->delete();

        // 5. Đơn ký gửi có phiếu `consignment_dispatch` đã giao (kể cả gán `order_id`) -> không trả key
        $consignmentSeed = $this->seedCompletedOrder($admin, OrderType::Consignment->value);
        $this->assertNotNull($consignmentSeed['stock']);
        $consignmentRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $consignmentSeed['customer']->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                [
                    'customer_stock_id' => $consignmentSeed['stock']->id,
                    'quantity'          => 20,
                ],
            ],
        ])->assertCreated();
        DB::table('shipments')
            ->where('id', (int) $consignmentRes->json('data.id'))
            ->update([
                'order_id'     => $consignmentSeed['order']->id,
                'delivered_at' => '2026-12-19 10:00:00',
            ]);

        // 6. Đơn có nhiều phiếu `direct_order` đã giao -> lấy thời điểm giao mới nhất
        $multiSeed = $this->seedCompletedOrder($admin, OrderType::OneTime->value);
        $firstMulti = $this->createDirectShipment($admin, $multiSeed['order'], ShipmentStatus::Delivered->value);
        $secondMulti = $firstMulti->replicate()->fill([
            'shipment_code' => 'SHP-MULTI-' . strtoupper(uniqid()),
        ]);
        $secondMulti->save();

        $olderTime = Carbon::parse('2026-12-18 07:00:00', 'UTC');
        $newerTime = Carbon::parse('2026-12-24 16:45:00', 'UTC');
        DB::table('shipments')->where('id', $firstMulti->id)->update([
            'delivered_at' => $olderTime->toDateTimeString(),
        ]);
        DB::table('shipments')->where('id', $secondMulti->id)->update([
            'delivered_at' => null,
            'updated_at'   => $newerTime->toDateTimeString(),
        ]);

        $result = $workflow->directDeliveredAtByOrderIds([
            $deliveredSeed['order']->id,
            $fallbackSeed['order']->id,
            $revertedSeed['order']->id,
            $softDeletedSeed['order']->id,
            $consignmentSeed['order']->id,
            $multiSeed['order']->id,
        ]);

        $this->assertArrayHasKey($deliveredSeed['order']->id, $result);
        $this->assertTrue(Carbon::parse($result[$deliveredSeed['order']->id])->equalTo($deliveredAt));
        $this->assertSame($deliveredAt->toIso8601String(), $result[$deliveredSeed['order']->id]);

        $this->assertArrayHasKey($fallbackSeed['order']->id, $result);
        $this->assertTrue(Carbon::parse($result[$fallbackSeed['order']->id])->equalTo($fallbackUpdatedAt));

        $this->assertArrayHasKey($multiSeed['order']->id, $result);
        $this->assertTrue(Carbon::parse($result[$multiSeed['order']->id])->equalTo($newerTime));

        $this->assertArrayNotHasKey($revertedSeed['order']->id, $result);
        $this->assertArrayNotHasKey($softDeletedSeed['order']->id, $result);
        $this->assertArrayNotHasKey($consignmentSeed['order']->id, $result);
    }
}
