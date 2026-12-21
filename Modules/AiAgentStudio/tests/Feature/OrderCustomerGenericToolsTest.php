<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Ai\Tools\AggregateDataTool;
use Modules\AiAgentStudio\Ai\Tools\DescribeResourceTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolResponse;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử tích hợp Task 3 — chạy Generic Tools thật
 * (`studio.query_data`, `studio.aggregate_data`, `studio.describe_resource`)
 * trực tiếp trên bảng SQL `orders`, `order_items`, `customers`.
 * =====================================================================
 */
class OrderCustomerGenericToolsTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected User $sales;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['order.view', 'order.manage', 'customer.view'] as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }

        $this->owner = User::query()->create([
            'name'     => 'Owner Test',
            'email'    => 't3_owner_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $this->owner->givePermissionTo(['order.view', 'order.manage', 'customer.view']);

        $this->sales = User::query()->create([
            'name'     => 'Sales Test',
            'email'    => 't3_sales_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $this->sales->givePermissionTo(['order.view', 'customer.view']);
    }

    public function test_order_aggregates_half_open_date_range_without_item_join_duplication(): void
    {
        $order1 = $this->createOrder('ORD-101', 'completed', 'paid', 500000, '2026-12-21 00:00:00', 'Ghi chú nội bộ 101');
        $order2 = $this->createOrder('ORD-102', 'pending', 'unpaid', 1200000, '2026-12-21 23:59:00', 'Ghi chú nội bộ 102');
        $this->createOrder('ORD-103', 'pending', 'unpaid', 1000000, '2026-12-22 00:00:00');
        $cancelled = $this->createOrder('ORD-104', 'cancelled', 'unpaid', 900000, '2026-12-21 12:00:00');

        // Thêm 2 dòng sản phẩm cho đơn 101 để kiểm tra KHÔNG bị đếm trùng đơn.
        OrderItem::query()->create([
            'order_id'     => $order1->id,
            'product_id'   => 1,
            'product_name' => 'Tem Decal Sữa',
            'sku'          => 'TEM-SUA',
            'unit'         => 'tem',
            'quantity'     => 500,
            'unit_price'   => 600,
            'line_total'   => 300000,
        ]);
        OrderItem::query()->create([
            'order_id'     => $order1->id,
            'product_id'   => 2,
            'product_name' => 'Tem Decal Trong',
            'sku'          => 'TEM-TRONG',
            'unit'         => 'tem',
            'quantity'     => 200,
            'unit_price'   => 1000,
            'line_total'   => 200000,
        ]);
        OrderItem::query()->create([
            'order_id'     => $order2->id,
            'product_id'   => 1,
            'product_name' => 'Tem Decal Sữa',
            'sku'          => 'TEM-SUA',
            'unit'         => 'tem',
            'quantity'     => 1000,
            'unit_price'   => 1200,
            'line_total'   => 1200000,
        ]);
        OrderItem::query()->create([
            'order_id'     => $cancelled->id,
            'product_id'   => 2,
            'product_name' => 'Tem Decal Trong',
            'sku'          => 'TEM-TRONG',
            'unit'         => 'tem',
            'quantity'     => 9999,
            'unit_price'   => 90,
            'line_total'   => 900000,
        ]);

        $ctx = new AgentExecutionContext(
            userId: $this->owner->id,
            variables: ['allowed_query_entities' => ['order', 'order_management', 'order_item']],
        );

        /** @var AggregateDataTool $aggTool */
        $aggTool = app(AggregateDataTool::class);
        /** @var QuerySystemDataTool $queryTool */
        $queryTool = app(QuerySystemDataTool::class);

        // G03: Đếm đơn ngày 21/12 (loại cancelled & loại 22/12 00:00:00).
        $countRes = json_decode($aggTool->execute([
            'resource'  => 'order',
            'operation' => 'count',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
                ['field' => 'status', 'op' => 'in', 'value' => ['pending', 'processing', 'completed']],
            ],
            'group_by' => ['status'],
        ], $ctx), true);

        $this->assertTrue($countRes['ok']);
        $this->assertSame(2, $countRes['meta']['matched']);
        $this->assertEqualsCanonicalizing([
            ['status' => 'completed', 'value' => 1],
            ['status' => 'pending', 'value' => 1],
        ], $countRes['data']['groups']);

        // G04: Tổng giá trị đơn ngày 21/12 (hợp lệ) = 1.700.000 VND.
        $sumRes = json_decode($aggTool->execute([
            'resource'  => 'order',
            'operation' => 'sum',
            'field'     => 'total_amount',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
                ['field' => 'status', 'op' => 'in', 'value' => ['pending', 'processing', 'completed']],
            ],
        ], $ctx), true);

        $this->assertTrue($sumRes['ok']);
        $this->assertEquals(1700000.0, $sumRes['data']['value']);
        $this->assertSame('VND', $sumRes['meta']['unit']);

        // G05: Đơn chưa thanh toán trên 1.000.000 VND -> chỉ ORD-102.
        $unpaidRes = json_decode($queryTool->execute([
            'entity'  => 'order',
            'fields'  => ['id', 'order_code', 'total_amount', 'payment_status'],
            'filters' => [
                ['field' => 'payment_status', 'op' => 'eq', 'value' => 'unpaid'],
                ['field' => 'total_amount', 'op' => 'gt', 'value' => 1000000],
            ],
        ], $ctx), true);

        $this->assertTrue($unpaidRes['ok']);
        $this->assertCount(1, $unpaidRes['items']);
        $this->assertSame('ORD-102', $unpaidRes['items'][0]['order_code']);

        // Sản phẩm bán chạy qua entity order_item (SUM(quantity) group_by product_name, loại cancelled).
        $topProducts = json_decode($aggTool->execute([
            'resource'  => 'order_item',
            'operation' => 'sum',
            'field'     => 'quantity',
            'filters'   => [
                ['field' => 'order_status', 'op' => 'in', 'value' => ['pending', 'processing', 'completed']],
            ],
            'group_by' => ['product_name'],
        ], $ctx), true);

        $this->assertTrue($topProducts['ok']);
        $this->assertSame('Tem Decal Sữa', $topProducts['data']['groups'][0]['product_name']);
        $this->assertSame(1500, $topProducts['data']['groups'][0]['value']);
        $this->assertSame('Tem Decal Trong', $topProducts['data']['groups'][1]['product_name']);
        $this->assertSame(200, $topProducts['data']['groups'][1]['value']);

        // G08: Sales không đọc được internal_note ở `order` (FIELD_FORBIDDEN), Owner đọc được ở `order_management`.
        $salesCtx = new AgentExecutionContext(
            userId: $this->sales->id,
            variables: ['allowed_query_entities' => ['order', 'order_management']],
        );
        $blockedNote = json_decode($queryTool->execute([
            'entity'  => 'order',
            'fields'  => ['order_code', 'internal_note'],
            'filters' => [],
        ], $salesCtx), true);
        $this->assertFalse($blockedNote['ok']);
        $this->assertSame(GenericToolResponse::ERR_FIELD_FORBIDDEN, $blockedNote['error']['code']);

        $ownerMgmt = json_decode($queryTool->execute([
            'entity'  => 'order_management',
            'fields'  => ['order_code', 'internal_note'],
            'filters' => [['field' => 'order_code', 'op' => 'eq', 'value' => 'ORD-102']],
        ], $ctx), true);
        $this->assertTrue($ownerMgmt['ok']);
        $this->assertSame('Ghi chú nội bộ 102', $ownerMgmt['items'][0]['internal_note']);
    }

    public function test_order_keyset_cursor_handles_duplicate_timestamps(): void
    {
        $this->createOrder('ORD-DUP-1', 'pending', 'unpaid', 100000, '2026-12-21 10:00:00');
        $this->createOrder('ORD-DUP-2', 'pending', 'unpaid', 200000, '2026-12-21 10:00:00');

        $ctx = new AgentExecutionContext(
            userId: $this->owner->id,
            variables: ['allowed_query_entities' => ['order']],
        );
        /** @var QuerySystemDataTool $queryTool */
        $queryTool = app(QuerySystemDataTool::class);

        $page1 = json_decode($queryTool->execute([
            'entity'  => 'order',
            'fields'  => ['id', 'order_code', 'created_at'],
            'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'pending']],
            'sorts'   => [['field' => 'created_at', 'direction' => 'asc']],
            'limit'   => 1,
        ], $ctx), true);

        $this->assertTrue($page1['has_more']);
        $this->assertSame('ORD-DUP-1', $page1['items'][0]['order_code']);

        $page2 = json_decode($queryTool->execute([
            'entity'  => 'order',
            'fields'  => ['id', 'order_code', 'created_at'],
            'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'pending']],
            'sorts'   => [['field' => 'created_at', 'direction' => 'asc']],
            'limit'   => 1,
            'cursor'  => $page1['next_cursor'],
        ], $ctx), true);

        $this->assertFalse($page2['has_more']);
        $this->assertSame('ORD-DUP-2', $page2['items'][0]['order_code']);
    }

    public function test_customer_new_today_inactive_30_days_and_city_search(): void
    {
        $c1 = Customer::query()->create([
            'name'       => 'Khách Quy Nhơn Mới',
            'phone'      => '0901111222',
            'address'    => '12 Nguyễn Tất Thành, TP. Quy Nhơn',
            'is_active'  => true,
            'last_order' => \Carbon\CarbonImmutable::parse('2026-12-21 09:00:00', 'Asia/Ho_Chi_Minh')->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
        ]);
        Customer::query()->whereKey($c1->id)->update([
            'created_at' => \Carbon\CarbonImmutable::parse('2026-12-21 08:30:00', 'Asia/Ho_Chi_Minh')->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
        ]);

        $c2 = Customer::query()->create([
            'name'       => 'Khách Lâu Chưa Mua',
            'phone'      => '0903333444',
            'address'    => 'TP.HCM',
            'is_active'  => true,
            'last_order' => \Carbon\CarbonImmutable::parse('2026-10-15 10:00:00', 'Asia/Ho_Chi_Minh')->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
        ]);
        Customer::query()->whereKey($c2->id)->update([
            'created_at' => \Carbon\CarbonImmutable::parse('2026-09-01 08:00:00', 'Asia/Ho_Chi_Minh')->setTimezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
        ]);

        $ctx = new AgentExecutionContext(
            userId: $this->owner->id,
            variables: ['allowed_query_entities' => ['customer']],
        );
        /** @var AggregateDataTool $aggTool */
        $aggTool = app(AggregateDataTool::class);
        /** @var QuerySystemDataTool $queryTool */
        $queryTool = app(QuerySystemDataTool::class);
        /** @var DescribeResourceTool $describeTool */
        $describeTool = app(DescribeResourceTool::class);

        // Describe trả supports_typed = true & supports_aggregate = true.
        $desc = json_decode($describeTool->execute(['resource' => 'customer'], $ctx), true);
        $this->assertTrue($desc['data']['supports_typed']);
        $this->assertTrue($desc['data']['supports_aggregate']);

        // G06: Đếm hồ sơ khách mới ngày 21/12/2026 -> 1.
        $newCount = json_decode($aggTool->execute([
            'resource'  => 'customer',
            'operation' => 'count',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
            ],
        ], $ctx), true);
        $this->assertTrue($newCount['ok']);
        $this->assertSame(1, $newCount['data']['value']);

        // Khách chưa mua lại trong 30 ngày (last_order < 2026-11-21).
        $inactiveRes = json_decode($queryTool->execute([
            'entity'  => 'customer',
            'fields'  => ['id', 'name', 'last_order'],
            'filters' => [
                ['field' => 'last_order', 'op' => 'lt', 'value' => '2026-11-21T00:00:00+07:00'],
            ],
        ], $ctx), true);
        $this->assertTrue($inactiveRes['ok']);
        $this->assertCount(1, $inactiveRes['items']);
        $this->assertSame('Khách Lâu Chưa Mua', $inactiveRes['items'][0]['name']);

        // Tìm khách ở Quy Nhơn.
        $qnRes = json_decode($queryTool->execute([
            'entity'  => 'customer',
            'keyword' => 'Quy Nhơn',
            'fields'  => ['id', 'name', 'address'],
        ], $ctx), true);
        $this->assertTrue($qnRes['ok']);
        $this->assertCount(1, $qnRes['items']);
        $this->assertSame('Khách Quy Nhơn Mới', $qnRes['items'][0]['name']);

        // Kết hợp keyword + typed filter (is_active = false) trên cùng 1 truy vấn.
        $cInactiveHue = Customer::query()->create([
            'name'      => 'Khách Huế Ngừng',
            'phone'     => '0905555666',
            'address'   => '27 Lê Lợi, TP. Huế',
            'is_active' => false,
        ]);
        $combinedRes = json_decode($queryTool->execute([
            'entity'  => 'customer',
            'keyword' => 'Huế',
            'filters' => [['field' => 'is_active', 'op' => 'eq', 'value' => false]],
            'fields'  => ['id', 'name', 'address', 'is_active'],
        ], $ctx), true);
        $this->assertTrue($combinedRes['ok']);
        $this->assertCount(1, $combinedRes['items']);
        $this->assertSame($cInactiveHue->id, $combinedRes['items'][0]['id']);
    }

    private function createOrder(
        string $code,
        string $status,
        string $paymentStatus,
        float $totalAmount,
        string $createdAt,
        ?string $internalNote = null,
    ): Order {
        $order = Order::query()->create([
            'order_code'     => $code,
            'customer_name'  => 'Khách Test',
            'customer_phone' => '0900000001',
            'status'         => $status,
            'payment_status' => $paymentStatus,
            'source'         => 'admin',
            'subtotal'       => $totalAmount,
            'total_amount'   => $totalAmount,
            'paid_amount'    => $paymentStatus === 'paid' ? $totalAmount : 0,
            'internal_note'  => $internalNote,
        ]);

        Order::query()->whereKey($order->id)->update([
            'created_at' => \Carbon\CarbonImmutable::parse($createdAt, 'Asia/Ho_Chi_Minh')
                ->setTimezone((string) config('app.timezone', 'UTC'))
                ->format('Y-m-d H:i:s'),
        ]);

        return $order->fresh();
    }
}
