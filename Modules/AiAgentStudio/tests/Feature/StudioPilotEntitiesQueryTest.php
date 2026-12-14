<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Agents\DynamicStudioAgent;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Integration test Giai đoạn 2 — kiểm chứng 3 nguồn
 * dữ liệu thật (`product`, `order`, `customer`) qua `studio.query_data`.
 * =====================================================================
 */
class StudioPilotEntitiesQueryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['product.view', 'order.view', 'customer.view'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    private function makeUser(array $perms = []): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Pilot Tester {$seq}",
            'email'    => "pilot-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    public function test_product_order_and_customer_entities_are_registered_on_boot(): void
    {
        /** @var QueryableEntityRegistryContract $registry */
        $registry = app(QueryableEntityRegistryContract::class);

        $this->assertTrue($registry->has('product'));
        $this->assertTrue($registry->has('order'));
        $this->assertTrue($registry->has('customer'));
    }

    public function test_tool_queries_product_list_and_single_detail_with_variants(): void
    {
        $user = $this->makeUser(['product.view']);

        $activeProduct = Product::query()->create([
            'name'               => 'Hộp Giấy Kraft Cao Cấp',
            'sku'                => 'HG-KRAFT-88',
            'short_description'  => 'Hộp kraft 300gsm cho mỹ phẩm.',
            'description'        => 'Bài giới thiệu chi tiết chất liệu Kraft Nhật.',
            'consultation_notes' => 'Miễn phí khuôn bế từ 500 hộp.',
            'price'              => 4800,
            'unit'               => 'hộp',
            'min_order_qty'      => 100,
            'has_variants'       => true,
            'status'             => ProductStatus::Active->value,
        ]);
        $activeProduct->variants()->create([
            'name'       => 'Size M (20x15x8cm)',
            'sku'        => 'HG-KRAFT-88-M',
            'price'      => 5200,
            'is_default' => true,
            'is_active'  => true,
        ]);

        Product::query()->create([
            'name'   => 'Hộp Nháp Chưa Bán',
            'sku'    => 'HG-DRAFT-01',
            'price'  => 9999,
            'status' => ProductStatus::Draft->value,
        ]);

        $tool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $ctx = new AgentExecutionContext(
            userId: $user->id,
            variables: ['allowed_query_entities' => ['product']],
        );

        // 1. Tìm danh sách: mặc định bỏ qua sản phẩm draft
        $listJson = json_decode($tool->execute([
            'entity'  => 'product',
            'keyword' => 'Hộp',
            'fields'  => ['id', 'name', 'price'],
        ], $ctx), true);

        $this->assertTrue($listJson['ok'] ?? false);
        $this->assertSame(1, $listJson['count'] ?? 0);
        $this->assertSame('Hộp Giấy Kraft Cao Cấp', $listJson['items'][0]['name'] ?? null);
        $this->assertArrayNotHasKey('description', $listJson['items'][0]);

        // 2. Lấy chi tiết 1 sản phẩm theo code/SKU kèm consultation_notes & variants trong 1 lượt
        $detailJson = json_decode($tool->execute([
            'entity'   => 'product',
            'code'     => 'HG-KRAFT-88',
            'fields'   => ['name', 'consultation_notes', 'description'],
            'includes' => ['variants'],
        ], $ctx), true);

        $this->assertTrue($detailJson['ok'] ?? false);
        $this->assertSame(1, $detailJson['count'] ?? 0);
        $item = $detailJson['items'][0];
        $this->assertSame('Miễn phí khuôn bế từ 500 hộp.', $item['consultation_notes'] ?? null);
        $this->assertSame('Size M (20x15x8cm)', $item['variants'][0]['name'] ?? null);
    }

    public function test_tool_queries_order_and_hides_internal_note_and_enforces_customer_permission(): void
    {
        $orderOnlyUser = $this->makeUser(['order.view']);
        $fullUser = $this->makeUser(['order.view', 'customer.view']);

        $customer = Customer::query()->create([
            'name'      => 'Trần Minh Thư',
            'phone'     => '0918888999',
            'address'   => '99 Lê Lợi, Q1',
            'note'      => 'Khách VIP in bao bì hàng tháng',
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'order_code'      => 'ORD-20261214-TEST',
            'customer_id'     => $customer->id,
            'customer_name'   => $customer->name,
            'customer_phone'  => $customer->phone,
            'status'          => OrderStatus::InProduction->value,
            'payment_status'  => OrderPaymentStatus::Partial->value,
            'subtotal'        => 2000000,
            'total_amount'    => 2000000,
            'paid_amount'     => 800000,
            'note'            => 'Giao trước 17h',
            'internal_note'   => 'CHIET KHAU NOI BO 12% CHO XƯỞNG B',
        ]);
        $order->items()->create([
            'product_name'        => 'Túi Giấy Ivory',
            'quantity'            => 400,
            'unit_price'          => 5000,
            'line_total'          => 2000000,
            'specifications_note' => 'Dây dù trắng',
        ]);

        $tool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);

        // 1. Đọc Order kèm items + thử đòi internal_note (phải bị lọc bỏ)
        $orderCtx = new AgentExecutionContext(
            userId: $orderOnlyUser->id,
            variables: ['allowed_query_entities' => ['order', 'customer']],
        );
        $orderJson = json_decode($tool->execute([
            'entity'   => 'order',
            'code'     => 'ord-20261214-test',
            'fields'   => ['order_code', 'status_label', 'remaining_amount', 'note', 'internal_note'],
            'includes' => ['items'],
        ], $orderCtx), true);

        $this->assertTrue($orderJson['ok'] ?? false);
        $row = $orderJson['items'][0];
        $this->assertSame('ORD-20261214-TEST', $row['order_code']);
        $this->assertSame('Đang sản xuất', $row['status_label']);
        $this->assertEquals(1200000, $row['remaining_amount']);
        $this->assertArrayNotHasKey('internal_note', $row);
        $this->assertSame('Túi Giấy Ivory', $row['items'][0]['product_name'] ?? null);

        // 2. User không có quyền customer.view bị từ chối khi hỏi customer
        $deniedCustomer = json_decode($tool->execute([
            'entity'  => 'customer',
            'keyword' => '0918888999',
        ], $orderCtx), true);
        $this->assertFalse($deniedCustomer['ok'] ?? true);
        $this->assertSame('permission_denied', $deniedCustomer['error'] ?? null);

        // 3. User có customer.view truy vấn thành công
        $fullCtx = new AgentExecutionContext(
            userId: $fullUser->id,
            variables: ['allowed_query_entities' => ['order', 'customer']],
        );
        $customerJson = json_decode($tool->execute([
            'entity'  => 'customer',
            'keyword' => '0918888999',
            'fields'  => ['id', 'name', 'note'],
        ], $fullCtx), true);
        $this->assertTrue($customerJson['ok'] ?? false);
        $this->assertSame('Trần Minh Thư', $customerJson['items'][0]['name'] ?? null);
        $this->assertSame('Khách VIP in bao bì hàng tháng', $customerJson['items'][0]['note'] ?? null);

        // 4. DynamicStudioAgent sinh mô tả chỉ gồm các entity được cấp
        $agent = AiAgent::query()->create([
            'code'                        => 'shop_advisor_demo',
            'name'                        => 'Shop Advisor Demo',
            'module_scope'                => AiAgent::SCOPE_OMNI_INBOX,
            'system_prompt'               => 'Bạn là nhân viên tư vấn.',
            'enabled_tools_json'          => [QuerySystemDataTool::KEY],
            'allowed_query_entities_json' => ['product', 'order'],
            'is_active'                   => true,
        ]);

        $sdkAgent = new DynamicStudioAgent(
            $agent,
            [],
            new AgentExecutionContext(userId: $fullUser->id, variables: ['allowed_query_entities' => ['product', 'order']]),
        );
        $prompt = (string) $sdkAgent->instructions();
        $this->assertStringContainsString('**product**', $prompt);
        $this->assertStringContainsString('**order**', $prompt);
        $this->assertStringNotContainsString('**customer**', $prompt);
    }

    public function test_http_endpoints_expose_query_entities_and_persist_agent_allowed_query_entities(): void
    {
        foreach (['agent.view', 'agent.create', 'agent.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }

        $admin = $this->makeUser(['agent.view', 'agent.create', 'agent.manage']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ai-agent-studio/query-entities')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonStructure([
                'data' => [
                    'items' => [['entity', 'module', 'label', 'fields', 'filters', 'includes']],
                    'grouped',
                ],
            ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/ai-agent-studio/agents/options')
            ->assertOk()
            ->assertJsonPath('data.query_entities.0.entity', 'customer');

        // Tạo Agent mới có phân quyền allowed_query_entities_json
        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/ai-agent-studio/agents', [
                'code'                        => 'http_query_agent',
                'name'                        => 'HTTP Query Agent',
                'module_scope'                => AiAgent::SCOPE_OMNI_INBOX,
                'system_prompt'               => 'Trợ lý tra cứu đơn hàng.',
                'enabled_tools_json'          => [QuerySystemDataTool::KEY],
                'allowed_query_entities_json' => ['product', 'order'],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.allowed_query_entities_json', ['product', 'order']);

        $agentId = (int) $createRes->json('data.id');

        // Từ chối entity không tồn tại (422)
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/ai-agent-studio/agents/{$agentId}", [
                'allowed_query_entities_json' => ['unknown_fake_entity'],
            ])
            ->assertStatus(422);

        // Cập nhật hợp lệ + duplicate giữ nguyên danh sách nguồn dữ liệu
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/ai-agent-studio/agents/{$agentId}", [
                'allowed_query_entities_json' => ['customer', 'order'],
            ])
            ->assertOk()
            ->assertJsonPath('data.allowed_query_entities_json', ['customer', 'order']);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/admin/ai-agent-studio/agents/{$agentId}/duplicate")
            ->assertStatus(201)
            ->assertJsonPath('data.allowed_query_entities_json', ['customer', 'order']);
    }
}
