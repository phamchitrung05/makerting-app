<?php

namespace Modules\Inventory\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryMovement;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test toàn diện cho `Modules/Inventory`.
 * =====================================================================
 */
class InventoryApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'product.view',
            'product.create',
            'product.update',
            'product.delete',
            'order.view',
            'order.create',
            'order.update',
            'order.delete',
            'order.manage',
            'inventory.view',
            'inventory.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeAdmin(array $permissions = []): User
    {
        $user = User::query()->create([
            'name'      => 'Inventory Tester',
            'email'     => 'inventory-' . uniqid() . '@example.com',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);

        if ($permissions === []) {
            $permissions = Permission::query()->where('guard_name', 'admin')->pluck('name')->all();
        }
        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_schema_permissions_and_ai_registries_are_configured(): void
    {
        $this->assertTrue(Schema::hasColumns('inventory_items', [
            'id', 'item_key', 'product_id', 'product_variant_id', 'sku',
            'product_name', 'variant_name', 'unit', 'on_hand_qty', 'reserved_qty',
            'available_qty', 'low_stock_threshold',
        ]));

        $this->assertTrue(Schema::hasColumns('inventory_movements', [
            'id', 'inventory_item_id', 'type', 'qty_delta', 'on_hand_after',
            'reserved_after', 'available_after', 'reference_type', 'reference_id', 'note',
        ]));

        $this->assertTrue(Schema::hasColumns('order_inventory_reservations', [
            'id', 'order_id', 'inventory_item_id', 'reserved_qty',
        ]));

        $permRegistry = app(PermissionRegistry::class)->all();
        $this->assertArrayHasKey('inventory', $permRegistry);

        /** @var QueryableEntityRegistryContract $entityRegistry */
        $entityRegistry = app(QueryableEntityRegistryContract::class);
        $this->assertTrue($entityRegistry->has('inventory'));

        /** @var ReportMetricRegistryContract $metricRegistry */
        $metricRegistry = app(ReportMetricRegistryContract::class);
        $this->assertNotNull($metricRegistry->get('inventory'));
    }

    public function test_product_creation_initializes_inventory_and_locks_existing_stock_on_update(): void
    {
        $admin = $this->makeAdmin();

        // 1. Tạo SP không nhập stock_qty -> mặc định 0 (không bao giờ null) & đồng bộ Inventory = 0.
        $zeroRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'   => 'Túi Giấy Kraft Trơn',
                'sku'    => 'TG-ZERO-01',
                'price'  => 2000,
                'status' => ProductStatus::Active->value,
            ])
            ->assertCreated();

        $zeroProductId = (int) $zeroRes->json('data.id');
        $this->assertSame(0, (int) Product::query()->findOrFail($zeroProductId)->stock_qty);
        $this->assertDatabaseHas('inventory_items', [
            'product_id'         => $zeroProductId,
            'product_variant_id' => null,
            'on_hand_qty'        => 0,
            'reserved_qty'       => 0,
            'available_qty'      => 0,
        ]);

        // 2. Tạo SP có variants với tồn ban đầu + thử sửa stock_qty trên SP/SKU cũ -> bị khóa, chỉ SKU mới được nhận tồn ban đầu.
        $varRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'         => 'Hộp Quà Tết Cao Cấp',
                'price'        => 15000,
                'unit'         => 'hộp',
                'has_variants' => true,
                'status'       => ProductStatus::Active->value,
                'variants'     => [
                    [
                        'name'      => 'Size S Đỏ',
                        'sku'       => 'HQT-S-RED',
                        'price'     => 15000,
                        'unit'      => 'hộp',
                        'stock_qty' => 500,
                    ],
                ],
            ])
            ->assertCreated();

        $varProductId = (int) $varRes->json('data.id');
        /** @var ProductVariant $v1 */
        $v1 = ProductVariant::query()->where('sku', 'HQT-S-RED')->firstOrFail();
        $this->assertSame(500, (int) $v1->stock_qty);
        $this->assertDatabaseHas('inventory_items', [
            'product_id'         => $varProductId,
            'product_variant_id' => $v1->id,
            'on_hand_qty'        => 500,
            'available_qty'      => 500,
        ]);
        $this->assertDatabaseHas('inventory_movements', [
            'type'      => InventoryMovementType::OpeningStock->value,
            'qty_delta' => 500,
        ]);

        // Cố tình gửi stock_qty=9999 vào SKU cũ HQT-S-RED + thêm SKU mới HQT-L-GOLD với stock_qty=300.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/product/products/{$varProductId}", [
                'name'         => 'Hộp Quà Tết Cao Cấp V2',
                'has_variants' => true,
                'variants'     => [
                    [
                        'id'        => $v1->id,
                        'name'      => 'Size S Đỏ',
                        'sku'       => 'HQT-S-RED',
                        'price'     => 16000,
                        'unit'      => 'hộp',
                        'stock_qty' => 9999,
                    ],
                    [
                        'name'      => 'Size L Vàng',
                        'sku'       => 'HQT-L-GOLD',
                        'price'     => 22000,
                        'unit'      => 'hộp',
                        'stock_qty' => 300,
                    ],
                ],
            ])
            ->assertOk();

        // SKU cũ giữ nguyên 500, SKU mới được ghi nhận 300 vào cả variants & inventory_items!
        $this->assertSame(500, (int) $v1->fresh()->stock_qty);
        $v2 = ProductVariant::query()->where('sku', 'HQT-L-GOLD')->firstOrFail();
        $this->assertSame(300, (int) $v2->stock_qty);
        $this->assertDatabaseHas('inventory_items', [
            'product_id'         => $varProductId,
            'product_variant_id' => $v2->id,
            'on_hand_qty'        => 300,
            'available_qty'      => 300,
        ]);
    }

    public function test_order_lifecycle_reserves_releases_and_deducts_stock_and_blocks_overselling(): void
    {
        $admin = $this->makeAdmin();

        $customer = Customer::query()->create([
            'name'      => 'Chuỗi Cà Phê Mộc',
            'phone'     => '0901222333',
            'is_active' => true,
        ]);

        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'      => 'Ly Giấy Nóng 12oz',
                'sku'       => 'LY-12OZ-INV',
                'price'     => 1800,
                'unit'      => 'ly',
                'stock_qty' => 1000,
                'status'    => ProductStatus::Active->value,
            ])
            ->assertCreated();

        $productId = (int) $createRes->json('data.id');
        /** @var InventoryItem $inv */
        $inv = InventoryItem::query()->where('product_id', $productId)->firstOrFail();

        // 1. Tạo Order A đặt 300 -> reserved=300, available=700, products.stock_qty=700.
        $orderARes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::OneTime->value,
                'status'      => OrderStatus::Pending->value,
                'items'       => [
                    ['product_id' => $productId, 'quantity' => 300, 'unit_price' => 1800],
                ],
            ])
            ->assertCreated();

        $orderAId = (int) $orderARes->json('data.id');
        $inv->refresh();
        $this->assertSame(1000, (int) $inv->on_hand_qty);
        $this->assertSame(300, (int) $inv->reserved_qty);
        $this->assertSame(700, (int) $inv->available_qty);
        $this->assertSame(700, (int) Product::query()->findOrFail($productId)->stock_qty);

        // 2. Order B đòi 800 (> 700 khả dụng) -> chặn 422!
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::OneTime->value,
                'status'      => OrderStatus::Pending->value,
                'items'       => [
                    ['product_id' => $productId, 'quantity' => 800, 'unit_price' => 1800],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        // 3. Sửa Order A từ 300 -> 500 -> reserved=500, available=500.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderAId}", [
                'status' => OrderStatus::Processing->value,
                'items'  => [
                    ['product_id' => $productId, 'quantity' => 500, 'unit_price' => 1800],
                ],
            ])
            ->assertOk();

        $inv->refresh();
        $this->assertSame(1000, (int) $inv->on_hand_qty);
        $this->assertSame(500, (int) $inv->reserved_qty);
        $this->assertSame(500, (int) $inv->available_qty);

        // 3b. Kiểm tra API danh sách Order đang được cấp hàng (`reservations`) trả đúng Order A đang giữ 500.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/inventory/items/{$inv->id}/reservations")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.order_id', $orderAId)
            ->assertJsonPath('data.items.0.customer_name', 'Chuỗi Cà Phê Mộc')
            ->assertJsonPath('data.items.0.order_status', 'processing')
            ->assertJsonPath('data.items.0.reserved_qty', 500);

        // 4. Order C giữ 200 -> rồi hủy Order C -> hoàn lại 200 về available=500.
        $orderCRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::OneTime->value,
                'status'      => OrderStatus::Pending->value,
                'items'       => [
                    ['product_id' => $productId, 'quantity' => 200, 'unit_price' => 1800],
                ],
            ])
            ->assertCreated();
        $orderCId = (int) $orderCRes->json('data.id');

        $inv->refresh();
        $this->assertSame(700, (int) $inv->reserved_qty);
        $this->assertSame(300, (int) $inv->available_qty);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderCId}", [
                'status' => OrderStatus::Cancelled->value,
            ])
            ->assertOk();

        $inv->refresh();
        $this->assertSame(500, (int) $inv->reserved_qty);
        $this->assertSame(500, (int) $inv->available_qty);

        // 5. Order D giữ 100 rồi xóa mềm Order D -> nhả giữ chỗ về 500.
        $orderDRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::OneTime->value,
                'status'      => OrderStatus::Pending->value,
                'items'       => [
                    ['product_id' => $productId, 'quantity' => 100, 'unit_price' => 1800],
                ],
            ])
            ->assertCreated();
        $orderDId = (int) $orderDRes->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/order/orders/{$orderDId}")
            ->assertNoContent();

        $inv->refresh();
        $this->assertSame(500, (int) $inv->reserved_qty);
        $this->assertSame(500, (int) $inv->available_qty);

        // 6. Chốt hoàn thành Order A -> on_hand_qty giảm 1000 -> 500, reserved_qty = 0, available_qty = 500.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderAId}", [
                'status' => OrderStatus::Completed->value,
            ])
            ->assertOk();

        $inv->refresh();
        $this->assertSame(500, (int) $inv->on_hand_qty);
        $this->assertSame(0, (int) $inv->reserved_qty);
        $this->assertSame(500, (int) $inv->available_qty);
        $this->assertSame(500, (int) Product::query()->findOrFail($productId)->stock_qty);
        $this->assertDatabaseHas('inventory_movements', [
            'inventory_item_id' => $inv->id,
            'type'              => InventoryMovementType::OrderDeduct->value,
            'qty_delta'         => -500,
        ]);

        // Sau khi hoàn thành đơn, danh sách Order đang được cấp hàng trở về rỗng (0).
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/inventory/items/{$inv->id}/reservations")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 0);
    }

    public function test_inventory_operations_guards_movements_permissions_and_ai_tools(): void
    {
        $manager = $this->makeAdmin(['product.create', 'order.create', 'inventory.view', 'inventory.manage']);
        $viewerOnly = $this->makeAdmin(['inventory.view']);

        $customer = Customer::query()->create(['name' => 'Shop Xanh', 'is_active' => true]);

        $prodRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'      => 'Túi Zip Bạc Đáy Đứng',
                'sku'       => 'TZ-BAC-100',
                'price'     => 900,
                'unit'      => 'cái',
                'stock_qty' => 200,
                'status'    => ProductStatus::Active->value,
            ])
            ->assertCreated();

        $productId = (int) $prodRes->json('data.id');
        /** @var InventoryItem $item */
        $item = InventoryItem::query()->where('product_id', $productId)->firstOrFail();

        // Giữ chỗ 150 qua đơn hàng -> available = 50, reserved = 150, on_hand = 200.
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::OneTime->value,
                'status'      => OrderStatus::Pending->value,
                'items'       => [
                    ['product_id' => $productId, 'quantity' => 150, 'unit_price' => 900],
                ],
            ])
            ->assertCreated();

        // Nhập kho +300 -> on_hand=500, available=350, products.stock_qty=350.
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/v1/admin/inventory/items/{$item->id}/import", [
                'quantity' => 300,
                'note'     => 'Nhập thêm từ xưởng gia công đợt 2',
            ])
            ->assertOk()
            ->assertJsonPath('data.on_hand_qty', 500)
            ->assertJsonPath('data.reserved_qty', 150)
            ->assertJsonPath('data.available_qty', 350);

        $this->assertSame(350, (int) Product::query()->findOrFail($productId)->stock_qty);

        // Cố xuất 400 (> available 350) -> 422; xuất 50 -> on_hand=450, available=300.
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/v1/admin/inventory/items/{$item->id}/export", [
                'quantity' => 400,
                'note'     => 'Xuất hủy',
            ])
            ->assertStatus(422);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/v1/admin/inventory/items/{$item->id}/export", [
                'quantity' => 50,
                'note'     => 'Xuất mẫu cho khách',
            ])
            ->assertOk()
            ->assertJsonPath('data.on_hand_qty', 450)
            ->assertJsonPath('data.available_qty', 300);

        // Kiểm kê đặt on_hand_qty = 100 (< reserved 150) -> 422; đặt 170 -> available=20.
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/v1/admin/inventory/items/{$item->id}/adjust", [
                'on_hand_qty' => 100,
                'note'        => 'Kiểm kê sai',
            ])
            ->assertStatus(422);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/v1/admin/inventory/items/{$item->id}/adjust", [
                'on_hand_qty' => 170,
                'note'        => 'Kiểm kê cuối tháng',
            ])
            ->assertOk()
            ->assertJsonPath('data.on_hand_qty', 170)
            ->assertJsonPath('data.available_qty', 20);

        // Đặt ngưỡng cảnh báo = 25 -> available (20) <= 25 -> status = low_stock.
        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/v1/admin/inventory/items/{$item->id}/threshold", [
                'low_stock_threshold' => 25,
            ])
            ->assertOk()
            ->assertJsonPath('data.low_stock_threshold', 25)
            ->assertJsonPath('data.status', 'low_stock');

        // Danh sách, sổ cái movements & phân quyền viewer.
        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/inventory/items/options')
            ->assertOk();

        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/inventory/items?status=low_stock')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.summary_counts.low_stock', 1);

        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson("/api/v1/admin/inventory/items/{$item->id}/movements")
            ->assertOk()
            ->assertJsonPath('data.item.id', $item->id);

        $this->assertGreaterThanOrEqual(5, InventoryMovement::query()->where('inventory_item_id', $item->id)->count());

        $this->actingAs($viewerOnly, 'sanctum')
            ->postJson("/api/v1/admin/inventory/items/{$item->id}/import", ['quantity' => 10])
            ->assertStatus(403);

        // Kiểm tra AI Studio Tools (`studio.query_data` & `studio.executive_summary`).
        $aiCtx = new AgentExecutionContext(
            userId: $viewerOnly->id,
            variables: ['allowed_query_entities' => ['inventory']],
        );

        /** @var QuerySystemDataTool $queryTool */
        $queryTool = app(QuerySystemDataTool::class);
        $qResult = json_decode($queryTool->execute([
            'entity'   => 'inventory',
            'code'     => 'TZ-BAC-100',
            'includes' => ['movements'],
        ], $aiCtx), true);

        $this->assertTrue($qResult['ok']);
        $this->assertSame(1, $qResult['count']);
        $this->assertSame(170, $qResult['items'][0]['on_hand_qty']);
        $this->assertSame(150, $qResult['items'][0]['reserved_qty']);
        $this->assertSame(20, $qResult['items'][0]['available_qty']);
        $this->assertNotEmpty($qResult['items'][0]['movements']);

        /** @var ExecutiveSummaryTool $summaryTool */
        $summaryTool = app(ExecutiveSummaryTool::class);
        $sResult = json_decode($summaryTool->execute(['domains' => ['inventory']], $aiCtx), true);
        $this->assertTrue($sResult['ok']);
        $this->assertSame(1, $sResult['sections']['inventory']['metrics']['low_stock_skus']);
        $this->assertSame(170, $sResult['sections']['inventory']['metrics']['total_on_hand']);
        $this->assertSame(150, $sResult['sections']['inventory']['metrics']['total_reserved']);
        $this->assertSame(20, $sResult['sections']['inventory']['metrics']['total_available']);
    }

    public function test_product_grouped_list_and_product_sku_detail_dialog_endpoints(): void
    {
        $admin = $this->makeAdmin();

        $prodRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'           => 'Ly Giấy Trắng 2 Lớp 12oz',
                'price'          => 710,
                'unit'           => 'ly',
                'has_variants'   => true,
                'new_categories' => ['In ly'],
                'status'         => ProductStatus::Active->value,
                'variants'       => [
                    [
                        'name'      => 'A - 12oz',
                        'sku'       => 'LY-12OZ-A',
                        'price'     => 710,
                        'unit'      => 'ly',
                        'stock_qty' => 250,
                    ],
                    [
                        'name'      => 'B - 12oz',
                        'sku'       => 'LY-12OZ-B',
                        'price'     => 790,
                        'unit'      => 'ly',
                        'stock_qty' => 0,
                    ],
                ],
            ])
            ->assertCreated();

        $productId = (int) $prodRes->json('data.id');

        // Bảng chính gộp 1 dòng duy nhất cho SP này (2 SKU, tổng 250 tồn, 1 SKU hết -> status = low_stock).
        $listRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/inventory/products?search=LY-12OZ-B')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.product_id', $productId)
            ->assertJsonPath('data.items.0.sku_count', 2)
            ->assertJsonPath('data.items.0.on_hand_qty', 250)
            ->assertJsonPath('data.items.0.available_qty', 250)
            ->assertJsonPath('data.items.0.out_of_stock_skus', 1)
            ->assertJsonPath('data.items.0.status', 'low_stock')
            ->assertJsonPath('data.items.0.category_label', 'In ly')
            ->assertJsonPath('data.summary_counts.all', 1)
            ->assertJsonPath('data.summary_counts.low_stock', 1);

        $this->assertSame(250, (int) $listRes->json('data.summary_counts.total_on_hand'));

        // Dialog chi tiết SKU của sản phẩm trả thông tin SP + KPI + mảng SKUs kèm giá bán.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/inventory/products/{$productId}?date_from=" . now()->toDateString() . '&date_to=' . now()->toDateString())
            ->assertOk()
            ->assertJsonPath('data.product.product_id', $productId)
            ->assertJsonPath('data.product.category_label', 'In ly')
            ->assertJsonPath('data.summary.sku_count', 2)
            ->assertJsonPath('data.summary.total_on_hand', 250)
            ->assertJsonPath('data.summary.out_of_stock_skus', 1)
            ->assertJsonCount(2, 'data.skus')
            ->assertJsonPath('data.skus.0.sku', 'LY-12OZ-A')
            ->assertJsonPath('data.skus.0.selling_price', 710)
            ->assertJsonPath('data.skus.1.sku', 'LY-12OZ-B')
            ->assertJsonPath('data.skus.1.selling_price', 790);
    }
}
