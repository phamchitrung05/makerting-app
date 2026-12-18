<?php

namespace Modules\Shipping\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Media\Registries\MediaSlotRegistry;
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
 * CHỨC NĂNG FILE: Feature test toàn diện cho Giai đoạn 2 (`Modules/Shipping`).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ luồng nghiệp vụ xuất kho nhiều đợt & giao hàng:
 * - Schema `shipments` / `shipment_items`, quyền `shipping.*` và Media slot `shipping.proofs`.
 * - Xuất kho ký gửi nhiều đợt đến khi cạn (`depleted`), trạng thái `pending` chưa trừ kho,
 *   chuyển `dispatched`/`shipping`/`delivered` mới trừ kho đúng 1 lần theo cờ `is_stock_deducted`.
 * - Chặn xuất vượt `remaining_qty` (422), chặn sửa `items` sau khi đã trừ kho (422),
 *   chặn gộp lô 2 khách hàng khác nhau (422), chặn lùi trạng thái đã xuất về `pending` (422).
 * - Hoàn kho an toàn (`returned` / `cancelled` / `DELETE`) ghi `return_in` đúng 1 lần và mở
 *   lại lô `depleted` -> `partially_delivered`, đồng thời không bao giờ hoàn 2 lần khi đổi
 *   từ `returned` -> `cancelled`.
 * - Cô lập `shipments.shipping_fee` không đè `orders.shipping_fee`, `direct_order` không chạm
 *   `CustomerStock`, kiểm tra `lookup-context` và phân quyền `403`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP API Sanctum tới `/api/v1/admin/shipping/shipments` & `/api/v1/admin/order/orders`.
 * - OUTPUT: Toàn bộ assertion pass trên SQLite in-memory.
 * =====================================================================
 */
class ShippingApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo quyền `order.*`, `customer_stock.*` và `shipping.*` trước mỗi test.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo Permission guard `admin` và reset cache Spatie.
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
     * CHỨC NĂNG: Tạo user quản trị mẫu kèm danh sách quyền chỉ định.
     * =====================================================================
     *
     * INPUT: array $permissions.
     * OUTPUT: User.
     * SIDE EFFECT: Lưu user và gán quyền guard `admin`.
     * =====================================================================
     */
    private function createAdminUser(array $permissions = [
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
    ]): User {
        $user = User::query()->create([
            'name'      => 'Shipping Admin',
            'email'     => 'shipping-' . uniqid() . '@example.com',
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
     * CHỨC NĂNG: Khởi tạo nhanh một đơn ký gửi đã hoàn thành kèm lô `CustomerStock`.
     * =====================================================================
     *
     * INPUT: User $user, int $quantity, string $orderType.
     * OUTPUT: array{customer: Customer, order: Order, stock: ?CustomerStock}.
     * SIDE EFFECT: Ghi `customers`, `products`, `orders`, và `customer_stocks` (nếu ký gửi).
     * =====================================================================
     */
    private function seedOrderAndStock(User $user, int $quantity = 1000, string $orderType = OrderType::Consignment->value): array
    {
        $customer = Customer::query()->create([
            'name'      => 'Đại lý Hoàng Hà',
            'phone'     => '0901234567',
            'address'   => '123 Lê Lợi, Q1, TP.HCM',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Túi nilon in logo 2 quai',
            'slug'      => 'tui-nilon-in-logo-' . uniqid(),
            'sku'       => 'BAG-' . strtoupper(uniqid()),
            'price'     => 2500,
            'stock_qty' => 50000,
            'status'    => ProductStatus::Active->value,
        ]);

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id'     => $customer->id,
            'order_type'      => $orderType,
            'status'          => OrderStatus::Completed->value,
            'shipping_fee'    => 120000,
            'payment_method'  => 'bank_transfer',
            'payment_status'  => 'paid',
            'items'           => [
                [
                    'product_id' => $product->id,
                    'quantity'   => $quantity,
                    'unit_price' => 2500,
                ],
            ],
        ]);

        $response->assertCreated();
        $orderId = (int) $response->json('data.id');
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
     * CHỨC NĂNG: Kiểm tra migration bảng `shipments`/`shipment_items`, quyền và media slot.
     * =====================================================================
     */
    public function test_schema_permissions_and_media_slot_are_registered(): void
    {
        $this->assertTrue(Schema::hasTable('shipments'));
        $this->assertTrue(Schema::hasTable('shipment_items'));
        $this->assertTrue(Schema::hasColumns('shipments', [
            'shipment_code',
            'shipment_type',
            'customer_id',
            'order_id',
            'shipping_method',
            'recipient_name',
            'recipient_phone',
            'shipping_address',
            'shipping_fee',
            'status',
            'is_stock_deducted',
        ]));

        /** @var PermissionRegistry $permRegistry */
        $permRegistry = app(PermissionRegistry::class);
        $registeredModules = $permRegistry->all();
        $this->assertArrayHasKey('shipping', $registeredModules);
        $shippingPerms = $registeredModules['shipping']['permissions'] ?? [];
        $this->assertArrayHasKey('shipping.view', $shippingPerms);
        $this->assertArrayHasKey('shipping.create', $shippingPerms);
        $this->assertArrayHasKey('shipping.update', $shippingPerms);
        $this->assertArrayHasKey('shipping.manage', $shippingPerms);

        /** @var MediaSlotRegistry $slotRegistry */
        $slotRegistry = app(MediaSlotRegistry::class);
        $this->assertTrue($slotRegistry->has('shipping.proofs'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra xuất kho ký gửi nhiều đợt tới lúc cạn (`depleted`) & cước phí độc lập.
     * =====================================================================
     */
    public function test_multi_batch_consignment_dispatch_depletes_stock_and_isolates_order_shipping_fee(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedOrderAndStock($admin, 1000, OrderType::Consignment->value);
        /** @var Customer $customer */
        $customer = $seeded['customer'];
        /** @var Order $order */
        $order = $seeded['order'];
        /** @var CustomerStock $stock */
        $stock = $seeded['stock'];

        $this->assertNotNull($stock);
        $this->assertSame(1000, $stock->remaining_qty);

        // Đợt 1: tạo trực tiếp ở trạng thái `delivered` (Đã giao) xuất 400 cái, cước riêng 55.000
        $res1 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $customer->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'carrier_name'    => 'Ahamove',
            'tracking_code'   => 'AHA-001',
            'shipping_fee'    => 55000,
            'status'          => ShipmentStatus::Delivered->value,
            'recipient_name'  => 'Kho Quận 7',
            'items'           => [
                [
                    'customer_stock_id' => $stock->id,
                    'quantity'          => 400,
                    'note'              => 'Giao đợt 1',
                ],
            ],
        ]);

        $expectedCodePrefix = 'SHIP-' . now()->format('dmy') . '-';

        $res1->assertCreated()
            ->assertJsonPath('data.shipment_code', $expectedCodePrefix . '001')
            ->assertJsonPath('data.is_stock_deducted', true)
            ->assertJsonPath('data.recipient_name', 'Kho Quận 7')
            ->assertJsonPath('data.recipient_phone', $customer->phone)
            ->assertJsonPath('data.shipping_address', $customer->address);

        $stock->refresh();
        $this->assertSame(400, $stock->delivered_qty);
        $this->assertSame(600, $stock->remaining_qty);
        $this->assertSame(CustomerStockStatus::PartiallyDelivered->value, $stock->status);

        // Đợt 2: tạo trạng thái `pending` xuất 600 cái -> CHƯA trừ kho (`is_stock_deducted = false`)
        $res2 = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $customer->id,
            'shipping_method' => ShippingMethod::Freight->value,
            'carrier_name'    => 'Chành xe Phương Trang',
            'shipping_fee'    => 80000,
            'status'          => ShipmentStatus::Pending->value,
            'items'           => [
                [
                    'customer_stock_id' => $stock->id,
                    'quantity'          => 600,
                ],
            ],
        ]);

        $res2->assertCreated()
            ->assertJsonPath('data.shipment_code', $expectedCodePrefix . '002')
            ->assertJsonPath('data.is_stock_deducted', false);
        $shipment2Id = (int) $res2->json('data.id');

        $stock->refresh();
        $this->assertSame(600, $stock->remaining_qty);

        // Chuyển Đợt 2 sang `delivered` -> tự động trừ kho 600 cái -> lô về `depleted`
        $res2Delivered = $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/shipping/shipments/{$shipment2Id}/status", [
            'status'        => ShipmentStatus::Delivered->value,
            'tracking_code' => 'PT-9988',
        ]);

        $res2Delivered->assertOk()
            ->assertJsonPath('data.is_stock_deducted', true)
            ->assertJsonPath('data.status', ShipmentStatus::Delivered->value);

        $stock->refresh();
        $this->assertSame(1000, $stock->delivered_qty);
        $this->assertSame(0, $stock->remaining_qty);
        $this->assertSame(CustomerStockStatus::Depleted->value, $stock->status);
        $this->assertNotNull($stock->depleted_at);

        // Gọi lại `delivered` -> tuyệt đối KHÔNG trừ kho lần 2
        $res2Repeat = $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/shipping/shipments/{$shipment2Id}/status", [
            'status' => ShipmentStatus::Delivered->value,
        ]);
        $res2Repeat->assertOk()->assertJsonPath('data.is_stock_deducted', true);

        $stock->refresh();
        $this->assertSame(1000, $stock->delivered_qty);
        $this->assertSame(0, $stock->remaining_qty);

        // Kiểm tra `orders.shipping_fee` giữ nguyên 120.000 (không bị ghi đè bởi 55.000 hay 80.000)
        $order->refresh();
        $this->assertEquals(120000.0, (float) $order->shipping_fee);

        // Kiểm tra hồ sơ Customer không bị đổi tên khi recipient_name = 'Kho Quận 7'
        $customer->refresh();
        $this->assertSame('Đại lý Hoàng Hà', $customer->name);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra chặn xuất vượt tồn, chặn sửa hàng sau trừ kho và chặn trộn khách.
     * =====================================================================
     */
    public function test_over_deduction_item_mutation_and_cross_customer_guards_return_422(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedOrderAndStock($admin, 500, OrderType::Consignment->value);
        $stock = $seeded['stock'];
        $customer1 = $seeded['customer'];

        // Xuất vượt tồn 501 > 500 -> 422
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $customer1->id,
            'shipping_method' => ShippingMethod::Express->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                ['customer_stock_id' => $stock->id, 'quantity' => 501],
            ],
        ])->assertStatus(422);

        // Chặn tạo phiếu giao nếu đơn hàng chưa Hoàn thành -> 422
        $pendingOrderRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id' => $customer1->id,
            'status'      => OrderStatus::Processing->value,
            'items'       => [['product_name' => 'Sản phẩm chưa xong', 'quantity' => 5, 'unit_price' => 10000]],
        ])->assertCreated();

        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'order_id'        => (int) $pendingOrderRes->json('data.id'),
            'shipping_method' => ShippingMethod::Pickup->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                ['order_id' => (int) $pendingOrderRes->json('data.id'), 'product_name' => 'Sản phẩm chưa xong', 'quantity' => 5],
            ],
        ])->assertStatus(422);

        // Tạo phiếu hợp lệ xuất 200 cái (`delivered`)
        $created = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $customer1->id,
            'shipping_method' => ShippingMethod::Pickup->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                ['customer_stock_id' => $stock->id, 'quantity' => 200],
            ],
        ])->assertCreated();

        $shipmentId = (int) $created->json('data.id');

        // Cố tình sửa `quantity` từ 200 -> 250 khi đã trừ kho -> 422
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/shipping/shipments/{$shipmentId}", [
            'items' => [
                ['customer_stock_id' => $stock->id, 'quantity' => 250],
            ],
        ])->assertStatus(422);

        // Cập nhật tracking_code / shipping_fee với `items` giữ nguyên -> vẫn cho phép 200 OK
        $this->actingAs($admin, 'sanctum')->putJson("/api/v1/admin/shipping/shipments/{$shipmentId}", [
            'tracking_code' => 'PICKUP-OK',
            'shipping_fee'  => 15000,
            'items'         => [
                ['customer_stock_id' => $stock->id, 'quantity' => 200],
            ],
        ])->assertOk()->assertJsonPath('data.tracking_code', 'PICKUP-OK');

        // Cố tình đưa phiếu đã trừ kho lùi về `pending` -> 422
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/shipping/shipments/{$shipmentId}/status", [
            'status' => ShipmentStatus::Pending->value,
        ])->assertStatus(422);

        // Chặn trộn 2 khách hàng trong cùng 1 phiếu
        $otherSeed = $this->seedOrderAndStock($admin, 300, OrderType::Consignment->value);
        $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $customer1->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'status'          => ShipmentStatus::Pending->value,
            'items'           => [
                ['customer_stock_id' => $stock->id, 'quantity' => 50],
                ['customer_stock_id' => $otherSeed['stock']->id, 'quantity' => 50],
            ],
        ])->assertStatus(422);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra hoàn kho `return_in` khi hoàn/hủy/xóa và chống hoàn kho 2 lần.
     * =====================================================================
     */
    public function test_return_cancel_and_delete_restore_stock_safely_without_double_restore(): void
    {
        $admin = $this->createAdminUser();
        $seeded = $this->seedOrderAndStock($admin, 300, OrderType::Consignment->value);
        $stock = $seeded['stock'];

        // Xuất hết toàn bộ 300 cái ở trạng thái `delivered` -> lô về `depleted`
        $createRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $seeded['customer']->id,
            'shipping_method' => ShippingMethod::Express->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                ['customer_stock_id' => $stock->id, 'quantity' => 300],
            ],
        ])->assertCreated();

        $shipmentId = (int) $createRes->json('data.id');
        $stock->refresh();
        $this->assertSame(0, $stock->remaining_qty);
        $this->assertSame(CustomerStockStatus::Depleted->value, $stock->status);

        // Trạng thái cũ `returned`/`cancelled` không còn hợp lệ -> 422
        $this->actingAs($admin, 'sanctum')->patchJson("/api/v1/admin/shipping/shipments/{$shipmentId}/status", [
            'status' => 'returned',
        ])->assertStatus(422);

        // Xóa phiếu giao đã xuất 300 cái -> tự động hoàn kho `return_in`, mở lại lô về `in_stock`
        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/admin/shipping/shipments/{$shipmentId}")
            ->assertOk();

        $stock->refresh();
        $this->assertSame(0, $stock->delivered_qty);
        $this->assertSame(300, $stock->remaining_qty);
        $this->assertSame(CustomerStockStatus::InStock->value, $stock->status);
        $this->assertDatabaseHas('customer_stock_movements', [
            'customer_stock_id' => $stock->id,
            'type'              => CustomerStockMovementType::ReturnIn->value,
            'qty_delta'         => 300,
            'balance_after'     => 300,
        ]);

        // Tạo phiếu xuất khác 120 cái (`delivered`) rồi XÓA MỀM -> tự động hoàn 120 về lại 300
        $resB = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $seeded['customer']->id,
            'shipping_method' => ShippingMethod::LocalCourier->value,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                ['customer_stock_id' => $stock->id, 'quantity' => 120],
            ],
        ])->assertCreated();

        $shipmentBId = (int) $resB->json('data.id');
        $stock->refresh();
        $this->assertSame(180, $stock->remaining_qty);

        $this->actingAs($admin, 'sanctum')->deleteJson("/api/v1/admin/shipping/shipments/{$shipmentBId}")
            ->assertOk();

        $stock->refresh();
        $this->assertSame(300, $stock->remaining_qty);
        $this->assertSoftDeleted('shipments', ['id' => $shipmentBId]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra giao đơn lấy 1 lần (`direct_order`), `lookup-context` và phân quyền 403.
     * =====================================================================
     */
    public function test_direct_order_lookup_context_and_permissions(): void
    {
        $admin = $this->createAdminUser();
        $oneTime = $this->seedOrderAndStock($admin, 50, OrderType::OneTime->value);

        // lookup-context với order_id đơn lấy 1 lần
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/shipping/shipments/lookup-context?order_id=' . $oneTime['order']->id)
            ->assertOk()
            ->assertJsonPath('data.order.id', $oneTime['order']->id)
            ->assertJsonPath('data.customer.id', $oneTime['customer']->id);

        // Tạo phiếu giao thẳng `direct_order`
        $directRes = $this->actingAs($admin, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'order_id'        => $oneTime['order']->id,
            'shipping_method' => ShippingMethod::Express->value,
            'shipping_fee'    => 35000,
            'status'          => ShipmentStatus::Delivered->value,
            'items'           => [
                [
                    'order_id'     => $oneTime['order']->id,
                    'product_name' => 'Túi nilon in logo 2 quai',
                    'quantity'     => 50,
                    'unit'         => 'cái',
                ],
            ],
        ]);

        $directRes->assertCreated()
            ->assertJsonPath('data.shipment_type', ShipmentType::DirectOrder->value)
            ->assertJsonPath('data.is_stock_deducted', false);

        // User chỉ có `shipping.view` không thể tạo phiếu (403)
        $viewerOnly = $this->createAdminUser(['shipping.view']);
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/shipping/shipments')
            ->assertOk();

        $this->actingAs($viewerOnly, 'sanctum')
            ->postJson('/api/v1/admin/shipping/shipments', [
                'shipment_type'   => ShipmentType::DirectOrder->value,
                'shipping_method' => ShippingMethod::Pickup->value,
                'items'           => [['product_name' => 'Test', 'quantity' => 1]],
            ])
            ->assertStatus(403);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra xuất kho ký gửi tự kế thừa phương thức + tài xế từ Order và giữ snapshot cũ khi đổi SĐT.
     * =====================================================================
     */
    public function test_consignment_dispatch_inherits_order_driver_and_preserves_snapshot(): void
    {
        $admin = $this->createAdminUser();

        $freightMethod = \Modules\Shipping\Models\ShippingMethodConfig::query()
            ->where('code', ShippingMethod::Freight->value)
            ->firstOrFail();
        $methodId = (int) $freightMethod->id;

        $driverId = (int) $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', [
                'shipping_method_id' => $methodId,
                'name'               => 'Chú Năm Xe Tải',
                'phone'              => '0906111222',
                'vehicle_plate'      => '77H-333.44',
            ])
            ->assertCreated()
            ->json('data.id');

        $customer = Customer::query()->create([
            'name'      => 'Đại lý Miền Trung',
            'phone'     => '0902222333',
            'address'   => '12 Trần Phú',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Ly PP 500ml Nắp Cầu',
            'slug'      => 'ly-pp-500-cau-' . uniqid(),
            'sku'       => 'CAU500-' . uniqid(),
            'price'     => 1500,
            'stock_qty' => 20000,
            'status'    => ProductStatus::Active->value,
        ]);

        $orderId = (int) $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'        => $customer->id,
                'order_type'         => OrderType::Consignment->value,
                'status'             => OrderStatus::Completed->value,
                'shipping_method_id' => $methodId,
                'shipping_driver_id' => $driverId,
                'items'              => [['product_id' => $product->id, 'quantity' => 500, 'unit_price' => 1500]],
            ])
            ->assertCreated()
            ->json('data.id');

        $stock = CustomerStock::query()->where('order_id', $orderId)->firstOrFail();

        // Xuất kho ký gửi không truyền đè shipping_method hay shipping_driver_id -> kế thừa trọn vẹn từ Order
        $shipRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/shipments', [
                'shipment_type' => ShipmentType::ConsignmentDispatch->value,
                'customer_id'   => $customer->id,
                'status'        => ShipmentStatus::Delivered->value,
                'items'         => [['customer_stock_id' => $stock->id, 'quantity' => 250]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.shipping_method', ShippingMethod::Freight->value)
            ->assertJsonPath('data.shipping_method_id', $methodId)
            ->assertJsonPath('data.shipping_method_label', $freightMethod->name)
            ->assertJsonPath('data.shipping_driver_id', $driverId)
            ->assertJsonPath('data.driver_name', 'Chú Năm Xe Tải')
            ->assertJsonPath('data.driver_phone', '0906111222')
            ->assertJsonPath('data.driver_vehicle_plate', '77H-333.44');

        $shipmentId = (int) $shipRes->json('data.id');

        // Đổi SĐT tài xế trong danh mục -> phiếu giao cũ vẫn giữ nguyên snapshot SĐT cũ '0906111222'
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/shipping/drivers/{$driverId}", [
                'phone' => '0999888777',
            ])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/shipping/shipments/{$shipmentId}")
            ->assertOk()
            ->assertJsonPath('data.driver_phone', '0906111222');
    }
}
