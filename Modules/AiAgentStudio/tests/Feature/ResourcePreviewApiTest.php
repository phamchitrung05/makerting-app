<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolResponse;
use Modules\Identity\Models\User;
use Modules\Order\Models\Order;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 4 (`G14`) — API danh mục chi tiết và
 * chạy thử chỉ đọc (Preview / Playground) cho Nguồn dữ liệu.
 * =====================================================================
 */
class ResourcePreviewApiTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/api/v1/admin/ai-agent-studio';

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['agent.view', 'order.view', 'order.manage', 'customer.view'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }
    }

    public function test_query_entities_catalog_and_show_expose_typed_metadata(): void
    {
        $admin = $this->makeUser(['agent.view', 'order.view']);
        $headers = ['Authorization' => 'Bearer ' . $admin->createToken('test')->plainTextToken];

        $list = $this->getJson(self::BASE . '/query-entities', $headers)->assertOk();
        $items = $list->json('data.items');
        $this->assertCount(14, $items);

        $detail = $this->getJson(self::BASE . '/query-entities/order', $headers)
            ->assertOk()
            ->assertJsonPath('data.entity', 'order')
            ->assertJsonPath('data.supports_typed', true)
            ->assertJsonPath('data.supports_aggregate', true);

        $this->assertContains('gte', $detail->json('data.field_definitions.created_at.filter_ops'));
        $this->assertContains('lt', $detail->json('data.field_definitions.created_at.filter_ops'));
        $this->assertContains('status', $detail->json('data.group_by'));

        $this->getJson(self::BASE . '/query-entities/non_existent_resource', $headers)->assertNotFound();
    }

    public function test_preview_supports_query_aggregate_and_never_expands_agent_or_user_scope(): void
    {
        $owner = $this->makeUser(['agent.view', 'order.view', 'order.manage', 'customer.view']);
        $sales = $this->makeUser(['agent.view', 'order.view', 'customer.view']);
        $noView = $this->makeUser(['order.view']);

        $order = Order::query()->create([
            'order_code'     => 'ORD-PV-1',
            'customer_name'  => 'Khách Preview',
            'customer_phone' => '0900000099',
            'status'         => 'pending',
            'payment_status' => 'unpaid',
            'source'         => 'admin',
            'subtotal'       => 1500000,
            'total_amount'   => 1500000,
            'paid_amount'    => 0,
            'internal_note'  => 'Mật nội bộ',
        ]);
        Order::query()->whereKey($order->id)->update([
            'created_at' => CarbonImmutable::parse('2026-12-21 10:00:00', 'Asia/Ho_Chi_Minh')
                ->setTimezone((string) config('app.timezone', 'UTC'))
                ->format('Y-m-d H:i:s'),
        ]);

        // Người không có agent.view bị chặn 403.
        $noViewHeaders = ['Authorization' => 'Bearer ' . $noView->createToken('test')->plainTextToken];
        $this->postJson(self::BASE . '/query-entities/order/preview', ['mode' => 'query'], $noViewHeaders)->assertForbidden();

        // Owner chạy aggregate preview OK (reset auth guard cache giữa các user trong cùng 1 test).
        app('auth')->forgetGuards();
        $ownerHeaders = ['Authorization' => 'Bearer ' . $owner->createToken('test')->plainTextToken];
        $this->postJson(self::BASE . '/query-entities/order/preview', [
            'mode'      => 'aggregate',
            'operation' => 'sum',
            'field'     => 'total_amount',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
            ],
        ], $ownerHeaders)
            ->assertOk()
            ->assertJsonPath('data.result.ok', true)
            ->assertJsonPath('data.result.data.value', 1500000)
            ->assertJsonPath('data.result.meta.unit', 'VND');

        // G14: Mô phỏng Agent chỉ có `customer` -> bị chặn khi preview `order`.
        $limitedAgent = AiAgent::query()->create([
            'code'                        => 'test.customer_only',
            'name'                        => 'Customer Only Agent',
            'module_scope'                => AiAgent::SCOPE_GENERAL,
            'system_prompt'               => 'Test',
            'allowed_query_entities_json' => ['customer'],
            'is_active'                   => true,
        ]);

        $this->postJson(self::BASE . '/query-entities/order/preview', [
            'mode'     => 'query',
            'agent_id' => $limitedAgent->id,
        ], $ownerHeaders)
            ->assertOk()
            ->assertJsonPath('data.result.ok', false)
            ->assertJsonPath('data.result.error', 'entity_not_allowed');

        $this->postJson(self::BASE . '/query-entities/order/preview', [
            'mode'      => 'aggregate',
            'operation' => 'count',
            'agent_id'  => $limitedAgent->id,
        ], $ownerHeaders)
            ->assertOk()
            ->assertJsonPath('data.result.ok', false)
            ->assertJsonPath('data.result.error.code', GenericToolResponse::ERR_RESOURCE_UNAVAILABLE);

        // G14: User thiếu `order.manage` không đọc được `order_management` dù không chọn agent hạn chế.
        app('auth')->forgetGuards();
        $salesHeaders = ['Authorization' => 'Bearer ' . $sales->createToken('test')->plainTextToken];
        $this->postJson(self::BASE . '/query-entities/order_management/preview', [
            'mode' => 'query',
        ], $salesHeaders)
            ->assertOk()
            ->assertJsonPath('data.result.ok', false)
            ->assertJsonPath('data.result.error', 'permission_denied');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeUser(array $permissions): User
    {
        $user = User::query()->create([
            'name'     => 'Preview User',
            'email'    => 'preview_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $user->givePermissionTo($permissions);

        return $user;
    }
}
