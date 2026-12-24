<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Media\Models\MediaAsset;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductServiceItem;
use Modules\Taxonomy\Models\Category;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test toàn diện cho module Order.
 * =====================================================================
 */
class OrderApiTest extends TestCase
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
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    private function admin(array $perms = [
        'order.view',
        'order.create',
        'order.update',
        'order.manage',
    ]): User {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Order Admin {$seq}",
            'email'    => "order-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    public function test_orders_schema_and_registries_are_properly_configured(): void
    {
        $this->assertTrue(Schema::hasColumns('code_sequences', [
            'id',
            'scope',
            'sequence_key',
            'last_number',
        ]));

        $this->assertTrue(Schema::hasColumns('orders', [
            'id',
            'order_code',
            'customer_id',
            'status',
            'payment_status',
            'subtotal',
            'discount_amount',
            'shipping_fee',
            'service_fee',
            'total_amount',
            'paid_amount',
        ]));

        $this->assertFalse(Schema::hasColumns('orders', [
            'customer_name',
            'customer_phone',
            'customer_address',
        ]));

        $this->assertTrue(Schema::hasColumns('order_items', [
            'id',
            'order_id',
            'product_id',
            'product_variant_id',
            'product_name',
            'quantity',
            'unit_price',
            'line_total',
        ]));

        $permRegistry = app(PermissionRegistry::class);
        $this->assertArrayHasKey('order', $permRegistry->all());

        $toolRegistry = app(AgentToolRegistryContract::class);
        $this->assertFalse($toolRegistry->has('order.search'));
        $this->assertFalse($toolRegistry->has('order.get_detail'));
        $this->assertTrue(app(QueryableEntityRegistryContract::class)->has('order'));
    }

    public function test_admin_can_crud_orders_lookup_catalog_and_track_status(): void
    {
        $admin = $this->admin();

        $customer = Customer::query()->create([
            'name'      => 'Công ty Mỹ Phẩm Sen Đỏ',
            'phone'     => '0909123456',
            'address'   => '12 Nguyễn Huệ, Q1, TP.HCM',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Hộp Giấy Ivory Cao Cấp',
            'sku'       => 'HG-IVR-100',
            'price'     => 5000,
            'unit'      => 'hộp',
            'stock_qty' => 50000,
            'status'    => ProductStatus::Active->value,
        ]);

        $variant = $product->variants()->create([
            'name'       => 'Size 20x15x8cm - Cán màng mờ',
            'sku'        => 'HG-IVR-100-M',
            'price'      => 6000,
            'stock_qty'  => 50000,
            'is_default' => true,
            'is_active'  => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/options')
            ->assertOk()
            ->assertJsonCount(5, 'data.statuses')
            ->assertJsonCount(4, 'data.payment_statuses')
            ->assertJsonCount(2, 'data.payment_methods');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/lookup-customers?search=Sen')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $customer->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/lookup-products?search=Ivory')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $product->id)
            ->assertJsonPath('data.items.0.variants.0.id', $variant->id);

        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'     => $customer->id,
                'customer_name'   => $customer->name,
                'customer_phone'  => $customer->phone,
                'customer_address' => $customer->address,
                'status'          => OrderStatus::Processing->value,
                'payment_status'  => OrderPaymentStatus::Partial->value,
                'payment_method'  => OrderPaymentMethod::BankTransfer->value,
                'source'          => OrderSource::OmniInbox->value,
                'discount_amount' => 100000,
                'shipping_fee'    => 50000,
                'paid_amount'     => 1000000,
                'note'            => 'Giao giờ hành chính',
                'items'           => [
                    [
                        'product_id'          => $product->id,
                        'product_variant_id'  => $variant->id,
                        'product_name'        => $product->name,
                        'variant_name'        => $variant->name,
                        'sku'                 => $variant->sku,
                        'unit'                => 'hộp',
                        'quantity'            => 500,
                        'unit_price'          => 6000,
                        'specifications_note' => 'Ép kim logo vàng',
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.subtotal', 3000000)
            ->assertJsonPath('data.service_fee', 85000)
            ->assertJsonPath('data.total_amount', 3035000)
            ->assertJsonPath('data.remaining_amount', 2035000)
            ->assertJsonPath('data.items_count', 1);

        $orderId = (int) $createRes->json('data.id');
        $orderCode = (string) $createRes->json('data.order_code');
        $this->assertSame('ODR-' . now()->format('dmy') . '-001', $orderCode);
        $this->assertNotEmpty($createRes->json('data.delivery_status_label'));
        $this->assertNotNull($createRes->json('data.confirmed_at'));
        $this->assertNotNull($customer->fresh()->last_order);

        // Lọc theo danh sách & kiểm tra KPI doanh thu.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders?search={$orderCode}&status=processing&payment_status=partial")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.status_counts.processing', 1)
            ->assertJsonPath('data.status_counts.total_revenue', 3035000);

        // Chuyển nhanh trạng thái sang Hoàn thành & Đã thanh toán.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status'         => OrderStatus::Completed->value,
                'payment_status' => OrderPaymentStatus::Paid->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.paid_amount', 3035000)
            ->assertJsonPath('data.remaining_amount', 0);

        // Kiểm tra tra cứu đơn hàng qua studio.query_data (entity = order).
        $queryTool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $queryCtx = new AgentExecutionContext(
            userId: $admin->id,
            variables: ['allowed_query_entities' => ['order']],
        );

        $searchJson = json_decode($queryTool->execute([
            'entity'  => 'order',
            'keyword' => $orderCode,
        ], $queryCtx), true);
        $this->assertTrue($searchJson['ok'] ?? false);
        $this->assertSame(1, $searchJson['count'] ?? 0);

        $detailJson = json_decode($queryTool->execute([
            'entity' => 'order',
            'code'   => $orderCode,
            'fields' => ['order_code', 'status'],
        ], $queryCtx), true);
        $this->assertTrue($detailJson['ok'] ?? false);
        $this->assertSame('completed', $detailJson['items'][0]['status'] ?? null);

        // Xóa mềm đơn hàng.
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertStatus(204);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertStatus(404);
    }

    public function test_permissions_are_enforced_on_order_routes(): void
    {
        $noPermUser = $this->admin([]);
        $viewer = $this->admin(['order.view']);

        $this->actingAs($noPermUser, 'sanctum')
            ->getJson('/api/v1/admin/order/orders')
            ->assertStatus(403);

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/order/orders')
            ->assertOk();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Test',
                'items'         => [['product_name' => 'Box', 'quantity' => 1, 'unit_price' => 1000]],
            ])
            ->assertStatus(403);
    }

    public function test_order_items_link_default_or_variant_sku_and_preserve_snapshot_after_sku_change_or_delete(): void
    {
        $admin = $this->admin();

        $simpleProduct = Product::query()->create([
            'name'         => 'Ly Nhựa PP 700ml',
            'sku'          => 'LY-PP-700-DEF',
            'price'        => 1200,
            'unit'         => 'ly',
            'stock_qty'    => 50000,
            'has_variants' => false,
            'status'       => ProductStatus::Active->value,
        ]);

        $variantProduct = Product::query()->create([
            'name'         => 'Ly PET 500ml Cao Cấp',
            'sku'          => 'LY-PET-500-DEF',
            'price'        => 1500,
            'unit'         => 'ly',
            'stock_qty'    => 50000,
            'has_variants' => true,
            'status'       => ProductStatus::Active->value,
        ]);

        $variantSku = $variantProduct->variants()->create([
            'name'       => 'Nắp cầu + In 1 màu',
            'sku'        => 'LY-PET-500-NC',
            'price'      => 2200,
            'stock_qty'  => 50000,
            'is_default' => true,
            'is_active'  => true,
        ]);

        // Lookup theo mã SKU biến thể và kiểm tra `sku_options` có cả SKU mặc định lẫn SKU biến thể.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/lookup-products?search=LY-PET-500-NC')
            ->assertOk()
            ->assertJsonPath('data.items.0.id', $variantProduct->id)
            ->assertJsonPath('data.items.0.sku_options.0.sku', 'LY-PET-500-DEF')
            ->assertJsonPath('data.items.0.sku_options.1.sku', 'LY-PET-500-NC');

        // Lookup theo danh sách ID (preload khi sửa đơn).
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/lookup-products?ids={$simpleProduct->id},{$variantProduct->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.items.0.sku_options.0.sku', 'LY-PP-700-DEF');

        // Tạo đơn gồm:
        // 1) Sản phẩm không có variant_id -> tự nối vào SKU mặc định & snapshot giá 1200.
        // 2) Sản phẩm chọn variant_id -> snapshot SKU biến thể & giá 2200.
        // 3) Dòng nhập tay ngoài catalog (không product_id, không SKU).
        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Quán Trà Sữa Bông',
                'items'         => [
                    [
                        'product_id' => $simpleProduct->id,
                        'quantity'   => 100,
                    ],
                    [
                        'product_id'         => $variantProduct->id,
                        'product_variant_id' => $variantSku->id,
                        'quantity'           => 50,
                    ],
                    [
                        'product_name' => 'Phí lên file thiết kế riêng',
                        'quantity'     => 1,
                        'unit_price'   => 150000,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.items.0.sku', 'LY-PP-700-DEF')
            ->assertJsonPath('data.items.0.unit_price', 1200)
            ->assertJsonPath('data.items.0.line_total', 120000)
            ->assertJsonPath('data.items.1.sku', 'LY-PET-500-NC')
            ->assertJsonPath('data.items.1.variant_name', 'Nắp cầu + In 1 màu')
            ->assertJsonPath('data.items.1.unit_price', 2200)
            ->assertJsonPath('data.items.1.line_total', 110000)
            ->assertJsonPath('data.items.2.product_name', 'Phí lên file thiết kế riêng')
            ->assertJsonPath('data.subtotal', 380000);

        $orderId = (int) $createRes->json('data.id');
        $createdItems = $createRes->json('data.items');

        // Đổi giá + đổi SKU mặc định ở catalog, và XÓA CỨNG SKU biến thể khỏi DB.
        $simpleProduct->update([
            'name'  => 'Ly Nhựa PP 700ml (Mẫu mới)',
            'sku'   => 'LY-PP-700-NEW',
            'price' => 3500,
        ]);
        $variantSku->delete();
        $this->assertDatabaseMissing('product_variants', ['id' => $variantSku->id]);

        // Xem lại đơn hàng -> lịch sử snapshot phải giữ nguyên 100% giá & mã SKU lúc đặt.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.product_name', 'Ly Nhựa PP 700ml')
            ->assertJsonPath('data.items.0.sku', 'LY-PP-700-DEF')
            ->assertJsonPath('data.items.0.unit_price', 1200)
            ->assertJsonPath('data.items.1.sku', 'LY-PET-500-NC')
            ->assertJsonPath('data.items.1.variant_name', 'Nắp cầu + In 1 màu')
            ->assertJsonPath('data.items.1.unit_price', 2200)
            ->assertJsonPath('data.total_amount', 380000);

        // Cập nhật đơn hàng (giữ lại dòng có SKU biến thể đã bị xóa cứng) -> vẫn thành công & giữ đúng snapshot.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderId}", [
                'note'  => 'Đã chốt file in',
                'items' => $createdItems,
            ])
            ->assertOk()
            ->assertJsonPath('data.items.0.sku', 'LY-PP-700-DEF')
            ->assertJsonPath('data.items.0.unit_price', 1200)
            ->assertJsonPath('data.items.1.sku', 'LY-PET-500-NC')
            ->assertJsonPath('data.items.1.unit_price', 2200)
            ->assertJsonPath('data.total_amount', 380000);
    }

    public function test_creating_order_with_new_customer_flag_persists_customer_record(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'create_customer' => true,
                'customer_name'   => 'Trần Thị Mai',
                'items'           => [
                    ['product_name' => 'Hộp giấy', 'quantity' => 10, 'unit_price' => 5000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_phone']);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'create_customer'     => true,
                'customer_name'       => 'Trần Thị Mai',
                'customer_brand_name' => 'Tiệm trà sữa Mai',
                'customer_phone'      => '0901234567',
                'customer_address'    => '123 Lê Lợi, TP. Quy Nhơn, Bình Định',
                'customer_note'       => 'Khách ưu tiên giao sáng',
                'items'               => [
                    ['product_name' => 'Hộp giấy', 'quantity' => 10, 'unit_price' => 5000],
                ],
            ])
            ->assertStatus(201);

        $customerId = (int) $res->json('data.customer_id');
        $this->assertGreaterThan(0, $customerId);
        $this->assertDatabaseHas('customers', [
            'id'         => $customerId,
            'name'       => 'Trần Thị Mai',
            'brand_name' => 'Tiệm trà sữa Mai',
            'phone'      => '0901234567',
            'address'    => '123 Lê Lợi, TP. Quy Nhơn, Bình Định',
            'note'       => 'Khách ưu tiên giao sáng',
        ]);
    }

    public function test_customer_has_many_orders_and_last_order_and_validation_stay_consistent(): void
    {
        $admin = $this->admin();

        $customerA = Customer::query()->create([
            'name'      => 'Khách Nhiều Đơn A',
            'phone'     => '0905111222',
            'address'   => '10 Lê Lợi, Quy Nhơn',
            'is_active' => true,
        ]);
        $customerB = Customer::query()->create([
            'name'      => 'Khách B',
            'phone'     => '0905333444',
            'is_active' => true,
        ]);

        // Tạo đơn có customer_id không tồn tại -> 422.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => 999999,
                'items'       => [
                    ['product_name' => 'Túi giấy', 'quantity' => 10, 'unit_price' => 3000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_id']);

        // Tạo 2 đơn cho cùng 1 khách hàng mà không cần gửi trùng customer_name/phone/address.
        $res1 = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customerA->id,
                'items'       => [
                    ['product_name' => 'Hộp A', 'quantity' => 5, 'unit_price' => 10000],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.customer_name', 'Khách Nhiều Đơn A')
            ->assertJsonPath('data.customer.phone', '0905111222');

        $order1 = \Modules\Order\Models\Order::query()->findOrFail((int) $res1->json('data.id'));
        $olderCreatedAt = now()->subDays(5)->startOfSecond();
        $order1->forceFill(['created_at' => $olderCreatedAt])->save();

        $res2 = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customerA->id,
                'items'       => [
                    ['product_name' => 'Hộp B', 'quantity' => 2, 'unit_price' => 25000],
                ],
            ])
            ->assertStatus(201);
        $order2 = \Modules\Order\Models\Order::query()->findOrFail((int) $res2->json('data.id'));

        $this->assertSame(2, $customerA->orders()->count());
        $this->assertSame($customerA->id, $order1->customer?->id);
        $this->assertSame($order2->created_at->format('Y-m-d H:i:s'), $customerA->fresh()->last_order->format('Y-m-d H:i:s'));

        // Cập nhật đơn cũ (order1) -> last_order vẫn phải giữ mốc của order2 (mới nhất), không bị ghi lùi.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$order1->id}", [
                'note' => 'Cập nhật ghi chú đơn cũ',
            ])
            ->assertOk();
        $this->assertSame($order2->created_at->format('Y-m-d H:i:s'), $customerA->fresh()->last_order->format('Y-m-d H:i:s'));

        // Chuyển order2 sang customerB -> customerA lùi last_order về order1, customerB cập nhật last_order thành order2.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$order2->id}", [
                'customer_id' => $customerB->id,
            ])
            ->assertOk();
        $this->assertSame($olderCreatedAt->format('Y-m-d H:i:s'), $customerA->fresh()->last_order->format('Y-m-d H:i:s'));
        $this->assertSame($order2->created_at->format('Y-m-d H:i:s'), $customerB->fresh()->last_order->format('Y-m-d H:i:s'));

        // Xóa mềm order1 -> last_order của customerA về null.
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/order/orders/{$order1->id}")
            ->assertStatus(204);
        $this->assertNull($customerA->fresh()->last_order);
    }

    public function test_order_code_uses_daily_code_sequence_and_skips_preexisting_manual_codes(): void
    {
        $admin = $this->admin();
        $prefix = 'ODR-' . now()->format('dmy') . '-';

        $first = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Khách Sequence 1',
                'items'         => [['product_name' => 'Ly PP', 'quantity' => 10, 'unit_price' => 1000]],
            ])
            ->assertStatus(201);
        $this->assertSame($prefix . '001', $first->json('data.order_code'));

        // Tạo 1 đơn nhập tay chiếm trước mã -002 -> đơn tự động tiếp theo phải bỏ qua -002 và lấy -003.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'order_code'    => $prefix . '002',
                'customer_name' => 'Khách Nhập Tay',
                'items'         => [['product_name' => 'Ly PP', 'quantity' => 5, 'unit_price' => 1000]],
            ])
            ->assertStatus(201);

        $third = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Khách Sequence 3',
                'items'         => [['product_name' => 'Ly PP', 'quantity' => 20, 'unit_price' => 1000]],
            ])
            ->assertStatus(201);
        $this->assertSame($prefix . '003', $third->json('data.order_code'));

        $this->assertDatabaseHas('code_sequences', [
            'scope'        => 'order_code',
            'sequence_key' => $prefix,
            'last_number'  => 3,
        ]);
    }

    public function test_completed_order_locks_edits_and_supports_independent_workflow_payment_and_delivery(): void
    {
        $admin = $this->admin();

        $created = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Khách Workflow',
                'order_type'    => OrderType::OneTime->value,
                'status'        => OrderStatus::Pending->value,
                'items'         => [['product_name' => 'Ly giấy 500ml', 'quantity' => 100, 'unit_price' => 1000]],
            ])
            ->assertStatus(201);

        $orderId = (int) $created->json('data.id');

        // Chưa hoàn thành -> chưa cho thu tiền / xác nhận giao hàng qua workflow.
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$orderId}/workflow/collect-payment")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$orderId}/workflow/confirm-delivery")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Đẩy từng bước: pending -> processing -> completed.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", ['status' => OrderStatus::Processing->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'processing');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", ['status' => OrderStatus::Completed->value])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.delivery_status', 'not_delivered');

        // Đã hoàn thành -> chặn chỉnh sửa nội dung đơn qua PUT và chặn hủy đơn qua PATCH /status (HTTP 422).
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderId}", ['note' => 'Sửa trái phép'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order']);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status' => OrderStatus::Cancelled->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        // Giao hàng trước khi thu tiền -> độc lập hoàn toàn, thành công!
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$orderId}/workflow/confirm-delivery")
            ->assertOk()
            ->assertJsonPath('data.delivery_status', 'delivered')
            ->assertJsonPath('data.payment_status', 'unpaid');

        // Thu toàn bộ tiền sau khi giao hàng -> thành công & đồng bộ paid_amount!
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$orderId}/workflow/collect-payment", [
                'payment_method' => OrderPaymentMethod::Cash->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.paid_amount', 100000)
            ->assertJsonPath('data.remaining_amount', 0);
    }

    public function test_quick_shipping_method_driver_snapshot_and_direct_delivery_inheritance(): void
    {
        foreach (['shipping.view', 'shipping.create', 'shipping.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }

        $admin = $this->admin([
            'order.view',
            'order.create',
            'order.update',
            'order.manage',
            'shipping.view',
            'shipping.create',
            'shipping.manage',
        ]);

        // Lấy phương thức vận chuyển sẵn có (`freight`) và tạo nhanh tài xế mới từ form Order
        $freightMethod = \Modules\Shipping\Models\ShippingMethodConfig::query()->where('code', 'freight')->firstOrFail();
        $methodId = (int) $freightMethod->id;

        $driverRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/shipping/drivers', [
                'shipping_method_id' => $methodId,
                'name'               => 'Tài xế Hùng',
                'phone'              => '0907000111',
                'vehicle_plate'      => '77C-888.99',
            ])
            ->assertCreated();
        $driverId = (int) $driverRes->json('data.id');

        // Gán phương thức & tài xế vào Order -> tự động snapshot lên `orders`
        $orderRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name'      => 'Khách Chành Xe',
                'customer_phone'     => '0901999888',
                'order_type'         => OrderType::OneTime->value,
                'status'             => OrderStatus::Completed->value,
                'shipping_method_id' => $methodId,
                'shipping_driver_id' => $driverId,
                'items'              => [['product_name' => 'Ly PP 700ml', 'quantity' => 200, 'unit_price' => 1000]],
            ])
            ->assertCreated()
            ->assertJsonPath('data.shipping_method', 'freight')
            ->assertJsonPath('data.shipping_method_id', $methodId)
            ->assertJsonPath('data.shipping_method_name', $freightMethod->name)
            ->assertJsonPath('data.shipping_driver_id', $driverId)
            ->assertJsonPath('data.driver_name', 'Tài xế Hùng')
            ->assertJsonPath('data.driver_phone', '0907000111')
            ->assertJsonPath('data.driver_vehicle_plate', '77C-888.99');

        $orderId = (int) $orderRes->json('data.id');
        $orderCode = (string) $orderRes->json('data.order_code');

        // Đổi SĐT tài xế trong danh mục -> snapshot trên Order cũ không bị ghi đè
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/shipping/drivers/{$driverId}", [
                'phone' => '0907999000',
            ])
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.driver_phone', '0907000111');

        // Xác nhận giao đơn 1 lần -> Shipment kế thừa nguyên vẹn snapshot SĐT '0907000111' từ Order
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$orderId}/workflow/confirm-delivery")
            ->assertOk();

        $this->assertDatabaseHas('shipments', [
            'order_id'             => $orderId,
            'shipping_method'      => 'freight',
            'shipping_method_id'   => $methodId,
            'shipping_driver_id'   => $driverId,
            'driver_name'          => 'Tài xế Hùng',
            'driver_phone'         => '0907000111',
            'driver_vehicle_plate' => '77C-888.99',
        ]);

        // AI Query `order_management` tra cứu được thông tin tài xế đang chạy đơn này
        $queryTool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $centerCtx = new AgentExecutionContext(
            userId: $admin->id,
            variables: ['allowed_query_entities' => ['order_management']],
        );

        $mgmtJson = json_decode($queryTool->execute([
            'entity'       => 'order_management',
            'filters_json' => json_encode(['driver_keyword' => '77C-888.99']),
            'fields'       => ['order_code', 'shipping_method_name', 'driver_name', 'driver_phone', 'driver_vehicle_plate'],
        ], $centerCtx), true);

        $this->assertTrue($mgmtJson['ok'] ?? false);
        $this->assertSame(1, $mgmtJson['count'] ?? 0);
        $this->assertSame($orderCode, $mgmtJson['items'][0]['order_code']);
        $this->assertSame($freightMethod->name, $mgmtJson['items'][0]['shipping_method_name']);
        $this->assertSame('Tài xế Hùng', $mgmtJson['items'][0]['driver_name']);
        $this->assertSame('0907000111', $mgmtJson['items'][0]['driver_phone']);

        // OrderResource trả sẵn print_url để OrderList mở thẳng trang in không cần chờ API thứ 2
        $detailPrintUrl = (string) $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertOk()
            ->json('data.print_url');
        $this->assertStringStartsWith("/orders/{$orderId}/print?", $detailPrintUrl);
        $this->get($detailPrintUrl)->assertOk();

        // Kiểm tra endpoint cấp Signed URL & render trang in A4 Malibu Print dạng tĩnh
        $printRes = $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}/print")
            ->assertOk()
            ->assertJsonPath('data.order_id', $orderId)
            ->assertJsonPath('data.order_code', $orderCode);

        $printUrl = (string) $printRes->json('data.print_url');
        $this->assertStringStartsWith("/orders/{$orderId}/print?", $printUrl);
        $this->assertStringContainsString('signature=', $printUrl);

        // Truy cập URL in hợp lệ -> 200 OK và đổ đúng dữ liệu động của đơn hàng
        $pageRes = $this->get($printUrl)->assertOk();
        $printHtml = $pageRes->getContent();
        $this->assertStringContainsString('ĐƠN ĐẶT HÀNG', $printHtml);
        $this->assertStringContainsString("#{$orderCode}", $printHtml);
        $this->assertStringContainsString('Khách Chành Xe', $printHtml);
        $this->assertStringContainsString('0901999888', $printHtml);
        $this->assertStringContainsString('Tài xế Hùng', $printHtml);
        $this->assertStringContainsString('77C-888.99', $printHtml);
        $this->assertStringContainsString('Ly PP 700ml', $printHtml);
        $this->assertStringContainsString('200.000 VNĐ', $printHtml);
        $this->assertStringContainsString('storage/malibu-rainbow.png', $printHtml);
        $this->assertStringContainsString('storage/malibu-print-logo.png', $printHtml);
        $this->assertStringContainsString('storage/QR.png', $printHtml);
        $this->assertStringContainsString('HỘ KINH DOANH MALIBU PRINT', $printHtml);

        // Truy cập URL không có signature hoặc chữ ký bị sửa -> 403 Forbidden
        $this->get("/orders/{$orderId}/print")->assertForbidden();
        $this->get($printUrl . 'tampered')->assertForbidden();
        $this->get("/orders/{$orderId}/print?expires=9999999999&signature=invalid")
            ->assertForbidden();
    }

    public function test_order_filters_and_snapshots_product_services_by_category(): void
    {
        $admin = $this->admin();

        $cupCategory = Category::query()->create([
            'name'   => 'In ly',
            'slug'   => 'in-ly',
            'scope'  => 'product',
            'status' => 'active',
        ]);
        $paperCategory = Category::query()->create([
            'name'   => 'In Giấy',
            'slug'   => 'in-giay',
            'scope'  => 'product',
            'status' => 'active',
        ]);

        $cupProduct = Product::factory()->create([
            'name'      => 'Ly Nhựa PET 500ml',
            'sku'       => 'PET-500-SVC',
            'price'     => 1000,
            'stock_qty' => 2000,
            'status'    => ProductStatus::Active->value,
        ]);
        $cupProduct->syncTaxonomyWithNew(['categories' => [$cupCategory->id], 'scope' => 'product']);

        $paperProduct = Product::factory()->create([
            'name'      => 'Túi Giấy Kraft 500g',
            'sku'       => 'KRAFT-500-SVC',
            'price'     => 2000,
            'stock_qty' => 2000,
            'status'    => ProductStatus::Active->value,
        ]);
        $paperProduct->syncTaxonomyWithNew(['categories' => [$paperCategory->id], 'scope' => 'product']);

        $cupService = ProductServiceItem::query()->create([
            'name'      => 'In ly 2 màu',
            'price'     => 250,
            'is_active' => true,
        ]);
        $cupService->syncTaxonomyWithNew(['categories' => [$cupCategory->id], 'scope' => 'product']);

        $paperService = ProductServiceItem::query()->create([
            'name'      => 'Ép kim túi giấy',
            'price'     => 500,
            'is_active' => true,
        ]);
        $paperService->syncTaxonomyWithNew(['categories' => [$paperCategory->id], 'scope' => 'product']);

        // Lookup products trả kèm category_ids & options trả product_services
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/options')
            ->assertOk()
            ->assertJsonCount(2, 'data.product_services');

        $lookupRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/lookup-products?ids=' . $cupProduct->id)
            ->assertOk();
        $this->assertSame([$cupCategory->id], $lookupRes->json('data.items.0.category_ids'));

        // Chọn dịch vụ của "In Giấy" cho sản phẩm "In ly" -> 422
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Khách test lệch danh mục',
                'items'         => [
                    [
                        'product_id'         => $cupProduct->id,
                        'quantity'           => 100,
                        'product_service_id' => $paperService->id,
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.product_service_id']);

        // Chọn dịch vụ đúng danh mục + 1 dòng "Không chọn dịch vụ" (null)
        $orderRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_name' => 'Khách đặt in chuẩn',
                'items'         => [
                    [
                        'product_id'         => $cupProduct->id,
                        'quantity'           => 100,
                        'product_service_id' => $cupService->id,
                    ],
                    [
                        'product_id'         => $paperProduct->id,
                        'quantity'           => 50,
                        'product_service_id' => null,
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.subtotal', 200000)
            ->assertJsonPath('data.service_fee', 25000)
            ->assertJsonPath('data.total_amount', 225000)
            ->assertJsonPath('data.items.0.product_service_id', $cupService->id)
            ->assertJsonPath('data.items.0.service_name', 'In ly 2 màu')
            ->assertJsonPath('data.items.0.service_unit_price', 250)
            ->assertJsonPath('data.items.0.service_total', 25000)
            ->assertJsonPath('data.items.1.product_service_id', null)
            ->assertJsonPath('data.items.1.service_total', 0);

        $orderId = (int) $orderRes->json('data.id');
        $printUrl = (string) $orderRes->json('data.print_url');

        // Tăng giá dịch vụ trong danh mục gốc -> đơn cũ khi xem/in vẫn giữ snapshot 250đ
        $cupService->update(['price' => 400]);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertOk()
            ->assertJsonPath('data.items.0.service_unit_price', 250)
            ->assertJsonPath('data.service_fee', 25000);

        // Trang in hiển thị đúng tên & tiền dịch vụ từ snapshot
        $printHtml = $this->get($printUrl)->assertOk()->getContent();
        $this->assertStringContainsString('Dịch vụ: In ly 2 màu', $printHtml);
        $this->assertStringContainsString('25.000', $printHtml);
        $this->assertStringContainsString('225.000 VNĐ', $printHtml);
    }

    public function test_core_table_schema_and_dynamic_filters_for_order_list(): void
    {
        $admin = $this->admin();
        $noPermUser = $this->admin([]);

        $this->actingAs($noPermUser, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/order')
            ->assertStatus(403);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/unknown-scope')
            ->assertStatus(404);

        $schemaRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/order')
            ->assertOk()
            ->assertJsonPath('data.scope', 'order');

        $filterKeys = array_column($schemaRes->json('data.filters') ?? [], 'key');
        $this->assertSame(
            ['status', 'customer_id', 'delivery_status', 'payment_status', 'order_type', 'is_urgent', 'created_from', 'created_to'],
            $filterKeys,
        );

        $c1 = Customer::factory()->create(['name' => 'Khách Filter A', 'phone' => '0908111222']);
        $c2 = Customer::factory()->create(['name' => 'Khách Filter B', 'phone' => '0908333444']);

        $o1Res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'     => $c1->id,
                'shipping_method' => 'express',
                'items'           => [['product_name' => 'Ly PET', 'quantity' => 10, 'unit_price' => 1000]],
            ])
            ->assertCreated();
        $o1Id = (int) $o1Res->json('data.id');

        $c2OrderRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'     => $c2->id,
                'shipping_method' => 'pickup',
                'order_type'      => 'consignment',
                'items'           => [['product_name' => 'Ly PP', 'quantity' => 10, 'unit_price' => 1000]],
            ])
            ->assertCreated();
        $c2OrderId = (int) $c2OrderRes->json('data.id');

        $today = now()->format('Y-m-d');
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders?customer_id={$c1->id}&delivery_status=not_delivered&created_from={$today}&created_to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $o1Id)
            ->assertJsonPath('data.items.0.delivery_status', 'not_delivered');

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$o1Id}/status", [
                'status' => OrderStatus::Processing->value,
            ])
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$o1Id}/status", [
                'status' => OrderStatus::Completed->value,
            ])
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/order/orders/{$o1Id}/workflow/confirm-delivery")
            ->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?delivery_status=delivered')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $o1Id)
            ->assertJsonPath('data.items.0.delivery_status', 'delivered')
            ->assertJsonPath('data.items.0.delivery_status_label', 'Đã giao');

        // Đơn ký gửi nhập kho -> vẫn là not_delivered; xuất 1 phần (5/10) -> partial; xuất nốt 5/10 -> delivered.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$c2OrderId}/status", ['status' => OrderStatus::Processing->value])
            ->assertOk();
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$c2OrderId}/status", ['status' => OrderStatus::Completed->value])
            ->assertOk()
            ->assertJsonPath('data.delivery_status', 'not_delivered');

        $stock = \Modules\CustomerStock\Models\CustomerStock::query()->where('order_id', $c2OrderId)->firstOrFail();
        $shippingService = app(\Modules\Shipping\Services\ShippingService::class);
        $shippingService->create([
            'shipment_type'   => \Modules\Shipping\Enums\ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $c2->id,
            'shipping_method' => \Modules\Shipping\Enums\ShippingMethod::Pickup->value,
            'status'          => \Modules\Shipping\Enums\ShipmentStatus::Delivered->value,
            'items'           => [['customer_stock_id' => $stock->id, 'quantity' => 5]],
        ], $admin->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?delivery_status=partial')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $c2OrderId)
            ->assertJsonPath('data.items.0.delivery_status', 'partial')
            ->assertJsonPath('data.items.0.delivery_status_label', 'Giao 1 phần');

        $shippingService->create([
            'shipment_type'   => \Modules\Shipping\Enums\ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $c2->id,
            'shipping_method' => \Modules\Shipping\Enums\ShippingMethod::Pickup->value,
            'status'          => \Modules\Shipping\Enums\ShipmentStatus::Delivered->value,
            'items'           => [['customer_stock_id' => $stock->id, 'quantity' => 5]],
        ], $admin->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?delivery_status=delivered')
            ->assertOk()
            ->assertJsonCount(2, 'data.items');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?delivery_status=not_delivered')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        // Kiểm tra Order đọc & lọc `payment_status` trực tiếp từ module Payment (kể cả khi `orders.payment_status` chưa đồng bộ tay)
        $paymentService = app(\Modules\Payment\Services\PaymentService::class);
        $payPending = $paymentService->create([
            'order_id'         => $c2OrderId,
            'customer_id'      => $c2->id,
            'transaction_type' => \Modules\Payment\Enums\PaymentTransactionType::Payment->value,
            'method'           => \Modules\Payment\Enums\PaymentMethod::BankTransfer->value,
            'amount'           => 4000,
            'status'           => \Modules\Payment\Enums\PaymentStatus::Pending->value,
        ], $admin->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders/{$c2OrderId}")
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.paid_amount', 0);

        $paymentService->updateStatus($payPending, \Modules\Payment\Enums\PaymentStatus::Confirmed->value, $admin->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?payment_status=partial')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $c2OrderId)
            ->assertJsonPath('data.items.0.payment_status', 'partial')
            ->assertJsonPath('data.items.0.paid_amount', 4000);
    }

    /**
     * CHỨC NĂNG: Kiểm tra endpoint `PATCH /orders/{order}/attachments` vẫn cho phép
     * bổ sung tệp đính kèm ngay cả khi đơn hàng đã `Hoàn thành` (khóa sửa nội dung).
     */
    public function test_completed_order_still_allows_updating_attachments(): void
    {
        $admin = $this->admin([
            'order.view',
            'order.create',
            'order.update',
        ]);

        $customer = Customer::factory()->create([
            'name'      => 'Khách Đính Kèm',
            'phone'     => '0909888777',
            'is_active' => true,
        ]);

        $asset1 = MediaAsset::create([
            'title'           => 'File thiet ke 1',
            'kind'            => 'document',
            'folder'          => 'orders',
            'checksum_sha256' => hash('sha256', 'order-attachment-1'),
            'uploaded_by'     => $admin->id,
        ]);
        $asset2 = MediaAsset::create([
            'title'           => 'File mau in 2',
            'kind'            => 'image',
            'folder'          => 'orders',
            'checksum_sha256' => hash('sha256', 'order-attachment-2'),
            'uploaded_by'     => $admin->id,
        ]);

        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'          => $customer->id,
                'status'               => OrderStatus::Completed->value,
                'shipping_method'      => 'pickup',
                'attachment_media_ids' => [$asset1->id],
                'items'                => [
                    ['product_name' => 'Ly in logo', 'quantity' => 100, 'unit_price' => 1200],
                ],
            ])
            ->assertCreated();

        $orderId = (int) $createRes->json('data.id');

        // Sửa nội dung chính bị chặn 422, nhưng bổ sung tệp đính kèm qua PATCH /attachments vẫn thành công.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderId}", ['note' => 'Sửa nội dung'])
            ->assertStatus(422);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/attachments", [
                'attachment_media_ids' => [$asset1->id, $asset2->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.attachment_media_ids', [$asset1->id, $asset2->id])
            ->assertJsonCount(2, 'data.attachments');

        // Thiếu quyền `order.update` sẽ bị chặn 403.
        $viewer = $this->admin(['order.view']);
        $this->actingAs($viewer, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/attachments", [
                'attachment_media_ids' => [$asset1->id],
            ])
            ->assertForbidden();
    }

    public function test_urgent_orders_pin_active_first_filter_toggle_and_report_to_center_agent(): void
    {
        $admin = $this->admin();
        $customer = Customer::query()->create([
            'name'      => 'Khách gấp',
            'phone'     => '0909888777',
            'is_active' => true,
        ]);

        $makeOrder = function (array $overrides) use ($admin, $customer): int {
            $res = $this->actingAs($admin, 'sanctum')
                ->postJson('/api/v1/admin/order/orders', array_merge([
                    'customer_id'     => $customer->id,
                    'status'          => OrderStatus::Pending->value,
                    'order_type'      => OrderType::OneTime->value,
                    'shipping_method' => 'pickup',
                    'items'           => [
                        ['product_name' => 'Hộp in logo', 'quantity' => 100, 'unit_price' => 2000],
                    ],
                ], $overrides))
                ->assertCreated();

            return (int) $res->json('data.id');
        };

        $normalOldId = $makeOrder(['is_urgent' => false, 'expected_delivery_at' => '2026-12-30']);
        $urgentLaterId = $makeOrder(['is_urgent' => true, 'expected_delivery_at' => '2026-12-28']);
        $urgentSoonId = $makeOrder(['is_urgent' => true, 'expected_delivery_at' => '2026-12-23']);
        $urgentNoDateId = $makeOrder(['is_urgent' => true, 'expected_delivery_at' => null]);
        $urgentCompletedId = $makeOrder(['is_urgent' => true, 'status' => OrderStatus::Completed->value, 'expected_delivery_at' => '2026-12-20']);
        $normalNewId = $makeOrder(['is_urgent' => false, 'expected_delivery_at' => '2026-12-25']);

        // 1. Default sort 5 tầng: urgent active -> pending/processing -> completed chưa đóng -> completed đã đóng -> cancelled (mỗi nhóm xếp ngày giao gần nhất trước).
        $listRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders')
            ->assertOk();

        $orderedIds = collect($listRes->json('data.items'))->pluck('id')->all();
        $this->assertSame([
            $urgentSoonId,
            $urgentLaterId,
            $urgentNoDateId,
            $normalNewId,
            $normalOldId,
            $urgentCompletedId,
        ], $orderedIds);

        // status_counts.urgent chỉ đếm đơn gấp còn hiệu lực (không tính đơn completed).
        $this->assertSame(3, (int) $listRes->json('data.status_counts.urgent'));

        // 2. Lọc theo is_urgent.
        $urgentOnly = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?is_urgent=1')
            ->assertOk();
        $this->assertCount(4, $urgentOnly->json('data.items'));

        $normalOnly = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders?is_urgent=0')
            ->assertOk();
        $this->assertCount(2, $normalOnly->json('data.items'));

        // 3. Toggle nhanh qua PATCH /status; chặn đổi cờ trên đơn completed.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$normalNewId}/status", ['is_urgent' => true])
            ->assertOk()
            ->assertJsonPath('data.is_urgent', true);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$urgentCompletedId}/status", ['is_urgent' => false])
            ->assertStatus(422)
            ->assertJsonValidationErrors('is_urgent');

        // 4. Center Agent metrics & query entity đọc đúng is_urgent.
        $summary = (new \Modules\Order\Ai\Reports\OrderReportMetricProvider())->summarize();
        $this->assertSame(4, $summary['backlog_snapshot']['urgent_active_count']);

        $rawQuery = app(AgentToolRegistryContract::class)
            ->get(QuerySystemDataTool::KEY)
            ->execute([
                'entity'       => 'order_management',
                'filters_json' => json_encode(['is_urgent' => true]),
                'fields'       => ['id', 'order_code', 'is_urgent', 'status'],
            ], new AgentExecutionContext(
                userId: $admin->id,
                variables: ['allowed_query_entities' => ['order_management']],
            ));

        $queryRes = is_string($rawQuery) ? json_decode($rawQuery, true) : $rawQuery;
        $this->assertTrue((bool) ($queryRes['ok'] ?? false));
        $this->assertCount(5, $queryRes['items']);
        $this->assertTrue(collect($queryRes['items'])->every(static fn (array $r): bool => $r['is_urgent'] === true));
    }
}
