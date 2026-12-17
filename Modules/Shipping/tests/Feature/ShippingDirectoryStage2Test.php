<?php

namespace Modules\Shipping\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;
use Modules\Shipping\Models\ShippingMethodConfig;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test Giai đoạn 2 API danh mục & luồng kế thừa `Order` -> `Shipping`.
 * =====================================================================
 *
 * Kiểm chứng:
 * - CRUD & thêm nhanh `shipping/methods` và `shipping/drivers` + phân quyền.
 * - `OrderController::options()` / `lookup-shipping` trả danh mục động từ `ShippingDirectoryContract`.
 * - Lưu `Order` tự động snapshot `driver_name`, `driver_phone`, `driver_vehicle_plate`
 *   và bảo toàn snapshot cũ khi sửa SĐT tài xế trong danh mục.
 * - `confirm-delivery` (`direct_order`) và `POST /shipments` (`consignment_dispatch`)
 *   tự kế thừa phương thức + tài xế từ `Order` và cho phép truyền đè tài xế khác.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP API Sanctum tới `order` và `shipping`.
 * - OUTPUT: Toàn bộ assertion pass trên DB test.
 * =====================================================================
 */
class ShippingDirectoryStage2Test extends TestCase
{
    use RefreshDatabase;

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
            'shipping.view',
            'shipping.create',
            'shipping.update',
            'shipping.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    private function createUser(array $permissions): User
    {
        $user = User::query()->create([
            'name'      => 'Stage2 User',
            'email'     => 'stage2-' . uniqid() . '@example.test',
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
     * CHỨC NĂNG: Kiểm tra CRUD & thêm nhanh `/methods`, `/drivers` cùng phân quyền.
     * =====================================================================
     */
    public function test_methods_and_drivers_crud_quick_add_and_permissions(): void
    {
        $viewer = $this->createUser(['shipping.view']);
        $orderStaff = $this->createUser(['order.view', 'order.create', 'order.update']);
        $manager = $this->createUser(['shipping.view', 'shipping.manage']);

        // Viewer xem được nhưng bị chặn thêm/sửa/xóa tài xế (403)
        $methodsRes = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/shipping/methods')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 4);

        $methodId = (int) $methodsRes->json('data.items.2.id');

        // Không cho phép tạo mới hay xóa phương thức vận chuyển qua API
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/shipping/methods', ['name' => 'Chành xe test'])
            ->assertStatus(405);

        $this->actingAs($manager, 'sanctum')
            ->deleteJson("/api/v1/admin/shipping/methods/{$methodId}")
            ->assertStatus(405);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', ['name' => 'Test', 'phone' => '0900'])
            ->assertStatus(403);

        // Nhân viên Order có thể thêm nhanh tài xế gắn vào phương thức sẵn có
        $quickDriverRes = $this->actingAs($orderStaff, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', [
                'shipping_method_id' => $methodId,
                'name'               => 'Anh Ba Tài Xế',
                'phone'              => '0908111222',
                'vehicle_plate'      => '77C-112.33',
                'vehicle_type'       => 'Xe tải 1.5T',
            ])
            ->assertCreated()
            ->assertJsonPath('data.shipping_method_id', $methodId);

        $driverId = (int) $quickDriverRes->json('data.id');

        // Nhân viên Order không có quyền shipping.manage thì bị chặn PUT/DELETE (403)
        $this->actingAs($orderStaff, 'sanctum')
            ->putJson("/api/v1/admin/shipping/drivers/{$driverId}", ['phone' => '0999888777'])
            ->assertStatus(403);

        // Quản lý có shipping.manage tìm theo biển số, cập nhật phương thức cố định và xóa mềm tài xế
        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/admin/shipping/drivers?q=77C-112.33')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.id', $driverId);

        $this->actingAs($manager, 'sanctum')
            ->putJson("/api/v1/admin/shipping/methods/{$methodId}", [
                'default_fee' => 50000,
            ])
            ->assertOk()
            ->assertJsonPath('data.default_fee', 50000);

        $this->actingAs($manager, 'sanctum')
            ->deleteJson("/api/v1/admin/shipping/drivers/{$driverId}")
            ->assertOk();

        $this->assertSoftDeleted('shipping_drivers', ['id' => $driverId]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `Order` đọc options động, lưu snapshot và bảo toàn lịch sử khi đổi SĐT tài xế.
     * =====================================================================
     */
    public function test_order_options_snapshot_and_direct_delivery_inheritance(): void
    {
        $admin = $this->createUser([
            'order.view',
            'order.create',
            'order.update',
            'shipping.view',
            'shipping.create',
            'shipping.manage',
        ]);

        $freightMethod = ShippingMethodConfig::query()->where('code', ShippingMethod::Freight->value)->firstOrFail();
        $methodId = (int) $freightMethod->id;

        $driverRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', [
                'shipping_method_id' => $methodId,
                'name'               => 'Chú Tư Giao Hàng',
                'phone'              => '0901000111',
                'vehicle_plate'      => '51D-456.78',
            ])
            ->assertCreated();
        $driverId = (int) $driverRes->json('data.id');

        // OrderController::options() & lookup-shipping phải trả danh mục phương thức sẵn có & tài xế mới tạo
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/options')
            ->assertOk()
            ->assertJsonFragment(['code' => ShippingMethod::Freight->value])
            ->assertJsonFragment(['phone' => '0901000111']);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/lookup-shipping?shipping_method_id={$methodId}")
            ->assertOk()
            ->assertJsonCount(1, 'data.shipping_drivers');

        $customer = Customer::query()->create([
            'name'      => 'Quán Trà Sữa Mai',
            'phone'     => '0988777666',
            'address'   => '45 Nguyễn Huệ',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Ly nhựa PP 700ml',
            'slug'      => 'ly-pp-700ml-' . uniqid(),
            'sku'       => 'PP700-' . uniqid(),
            'price'     => 900,
            'stock_qty' => 10000,
            'status'    => ProductStatus::Active->value,
        ]);

        // Tạo đơn lấy 1 lần gắn phương thức & tài xế -> tự snapshot tên/SĐT/biển số lên Order
        $orderRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'        => $customer->id,
                'order_type'         => OrderType::OneTime->value,
                'status'             => OrderStatus::Completed->value,
                'shipping_method_id' => $methodId,
                'shipping_driver_id' => $driverId,
                'items'              => [
                    ['product_id' => $product->id, 'quantity' => 500, 'unit_price' => 900],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.shipping_method', ShippingMethod::Freight->value)
            ->assertJsonPath('data.shipping_method_id', $methodId)
            ->assertJsonPath('data.shipping_method_name', $freightMethod->name)
            ->assertJsonPath('data.shipping_driver_id', $driverId)
            ->assertJsonPath('data.driver_name', 'Chú Tư Giao Hàng')
            ->assertJsonPath('data.driver_phone', '0901000111')
            ->assertJsonPath('data.driver_vehicle_plate', '51D-456.78');

        $orderId = (int) $orderRes->json('data.id');

        // Đổi SĐT tài xế ở danh mục -> Order cũ vẫn phải giữ SĐT snapshot cũ '0901000111'
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/shipping/drivers/{$driverId}", [
                'phone' => '0999222333',
            ])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.driver_phone', '0901000111');

        // Xác nhận giao đơn 1 lần -> Shipment tự kế thừa trọn vẹn từ Order (kể cả SĐT snapshot của đơn)
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$orderId}/workflow/confirm-delivery")
            ->assertOk();

        $shipment = Shipment::query()->where('order_id', $orderId)->firstOrFail();
        $this->assertSame(ShippingMethod::Freight->value, $shipment->shipping_method);
        $this->assertSame($methodId, $shipment->shipping_method_id);
        $this->assertSame($driverId, $shipment->shipping_driver_id);
        $this->assertSame('Chú Tư Giao Hàng', $shipment->driver_name);
        $this->assertSame('0901000111', $shipment->driver_phone);
        $this->assertSame('51D-456.78', $shipment->driver_vehicle_plate);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra xuất kho ký gửi tự kế thừa từ Order và hỗ trợ truyền đè tài xế khác.
     * =====================================================================
     */
    public function test_consignment_shipment_inherits_from_order_and_allows_override(): void
    {
        $admin = $this->createUser([
            'order.view',
            'order.create',
            'order.update',
            'shipping.view',
            'shipping.create',
            'shipping.update',
            'shipping.manage',
        ]);

        $localMethod = ShippingMethodConfig::query()->where('code', ShippingMethod::LocalCourier->value)->firstOrFail();
        $methodId = (int) $localMethod->id;

        $driverAId = (int) $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', [
                'shipping_method_id' => $methodId,
                'name'               => 'Tài xế A',
                'phone'              => '0905111000',
                'vehicle_plate'      => '77A-100.01',
            ])->json('data.id');

        $driverBId = (int) $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', [
                'shipping_method_id' => $methodId,
                'name'               => 'Tài xế B',
                'phone'              => '0905222000',
                'vehicle_plate'      => '77A-200.02',
            ])->json('data.id');

        $customer = Customer::query()->create([
            'name'      => 'Chuỗi Cà Phê X',
            'phone'     => '0912345678',
            'address'   => '90 Lê Duẩn',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Ly PET 500ml',
            'slug'      => 'ly-pet-500ml-' . uniqid(),
            'sku'       => 'PET500-' . uniqid(),
            'price'     => 1200,
            'stock_qty' => 20000,
            'status'    => ProductStatus::Active->value,
        ]);

        $orderId = (int) $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'        => $customer->id,
                'order_type'         => OrderType::Consignment->value,
                'status'             => OrderStatus::Completed->value,
                'shipping_method_id' => $methodId,
                'shipping_driver_id' => $driverAId,
                'items'              => [
                    ['product_id' => $product->id, 'quantity' => 1000, 'unit_price' => 1200],
                ],
            ])
            ->assertCreated()
            ->json('data.id');

        $stock = CustomerStock::query()->where('order_id', $orderId)->firstOrFail();

        // Đợt 1: KHÔNG truyền shipping_method hay shipping_driver_id -> tự kế thừa từ Order (Tài xế A)
        $res1 = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/shipments', [
                'shipment_type' => ShipmentType::ConsignmentDispatch->value,
                'customer_id'   => $customer->id,
                'status'        => ShipmentStatus::Dispatched->value,
                'items'         => [
                    ['customer_stock_id' => $stock->id, 'quantity' => 400],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.order_id', $orderId)
            ->assertJsonPath('data.shipping_method', ShippingMethod::LocalCourier->value)
            ->assertJsonPath('data.shipping_method_id', $methodId)
            ->assertJsonPath('data.shipping_method_label', $localMethod->name)
            ->assertJsonPath('data.shipping_driver_id', $driverAId)
            ->assertJsonPath('data.driver_name', 'Tài xế A')
            ->assertJsonPath('data.driver_phone', '0905111000')
            ->assertJsonPath('data.driver_vehicle_plate', '77A-100.01');

        $this->assertNotEmpty($res1->json('data.id'));

        // Đợt 2: Truyền đè shipping_driver_id = Tài xế B -> giữ phương thức từ Order nhưng đổi sang snapshot Tài xế B
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/shipments', [
                'shipment_type'      => ShipmentType::ConsignmentDispatch->value,
                'customer_id'        => $customer->id,
                'shipping_driver_id' => $driverBId,
                'status'             => ShipmentStatus::Dispatched->value,
                'items'              => [
                    ['customer_stock_id' => $stock->id, 'quantity' => 300],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.shipping_method', ShippingMethod::LocalCourier->value)
            ->assertJsonPath('data.shipping_method_id', $methodId)
            ->assertJsonPath('data.shipping_driver_id', $driverBId)
            ->assertJsonPath('data.driver_name', 'Tài xế B')
            ->assertJsonPath('data.driver_phone', '0905222000')
            ->assertJsonPath('data.driver_vehicle_plate', '77A-200.02');
    }
}
