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
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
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
        $this->assertTrue(Schema::hasColumns('orders', [
            'id',
            'order_code',
            'customer_id',
            'customer_name',
            'customer_phone',
            'status',
            'payment_status',
            'subtotal',
            'discount_amount',
            'shipping_fee',
            'total_amount',
            'paid_amount',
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
            'name'   => 'Hộp Giấy Ivory Cao Cấp',
            'sku'    => 'HG-IVR-100',
            'price'  => 5000,
            'unit'   => 'hộp',
            'status' => ProductStatus::Active->value,
        ]);

        $variant = $product->variants()->create([
            'name'       => 'Size 20x15x8cm - Cán màng mờ',
            'sku'        => 'HG-IVR-100-M',
            'price'      => 6000,
            'is_default' => true,
            'is_active'  => true,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/order/orders/options')
            ->assertOk()
            ->assertJsonCount(6, 'data.statuses')
            ->assertJsonCount(4, 'data.payment_statuses');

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
                'status'          => OrderStatus::Confirmed->value,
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
            ->assertJsonPath('data.total_amount', 2950000)
            ->assertJsonPath('data.remaining_amount', 1950000)
            ->assertJsonPath('data.items_count', 1);

        $orderId = (int) $createRes->json('data.id');
        $orderCode = (string) $createRes->json('data.order_code');
        $this->assertStringStartsWith('ORD-', $orderCode);
        $this->assertNotNull($createRes->json('data.confirmed_at'));
        $this->assertNotNull($customer->fresh()->last_order);

        // Lọc theo danh sách & kiểm tra KPI doanh thu.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/order/orders?search={$orderCode}&status=confirmed&payment_status=partial")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.status_counts.confirmed', 1)
            ->assertJsonPath('data.status_counts.total_revenue', 2950000);

        // Chuyển nhanh trạng thái sang Hoàn thành & Đã thanh toán.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status'         => OrderStatus::Completed->value,
                'payment_status' => OrderPaymentStatus::Paid->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.payment_status', 'paid')
            ->assertJsonPath('data.paid_amount', 2950000)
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
}
