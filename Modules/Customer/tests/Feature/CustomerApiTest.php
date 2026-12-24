<?php

namespace Modules\Customer\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Media\Models\MediaAsset;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test HTTP API cho module Customer (schema 8 cột).
 * =====================================================================
 *
 * Kiểm chứng schema bảng `customers` (8 cột chuẩn hóa không có `uuid`)
 * và toàn bộ endpoint quản trị:
 * - GET    /v1/admin/customer/customers (phân trang, tìm kiếm, lọc `is_active`, KPI)
 * - POST   /v1/admin/customer/customers (tạo mới, chuẩn hóa chuỗi & phone rỗng)
 * - GET    /v1/admin/customer/customers/{id}
 * - PUT    /v1/admin/customer/customers/{id}
 * - DELETE /v1/admin/customer/customers/{id}
 * - Kiểm tra phân quyền `customer.view` / `customer.create` / `customer.update` / `customer.manage`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : HTTP requests kèm Bearer Sanctum token trong SQLite `:memory:`.
 * - OUTPUT: Assertions kiểm chứng schema, HTTP status, BaseResponse và DB.
 * =====================================================================
 */
class CustomerApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo tập quyền module Customer cho guard `admin` trước mỗi test.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: void. SIDE EFFECT: tạo permissions trong DB test.
     * =====================================================================
     */
    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'customer.view',
            'customer.create',
            'customer.update',
            'customer.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * CHỨC NĂNG: Tạo user admin có tập quyền chỉ định phục vụ kiểm thử.
     * INPUT: array<int, string> $perms. OUTPUT: User.
     */
    private function admin(array $perms = [
        'customer.view',
        'customer.create',
        'customer.update',
        'customer.manage',
    ]): User {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Customer Admin {$seq}",
            'email'    => "customer-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /**
     * CHỨC NĂNG: Tạo header Authorization Bearer từ Sanctum token của user.
     * INPUT: User $user. OUTPUT: array<string, string>.
     */
    private function token(User $user): array
    {
        return ['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken];
    }

    public function test_customers_table_matches_exact_eight_columns(): void
    {
        $columns = Schema::getColumnListing('customers');
        sort($columns);

        $expected = [
            'address',
            'brand_name',
            'created_at',
            'id',
            'is_active',
            'last_order',
            'name',
            'note',
            'phone',
        ];
        sort($expected);

        $this->assertSame($expected, $columns);
    }

    public function test_admin_can_create_customer_including_sample_phone_formats(): void
    {
        $admin = $this->admin();

        $res = $this->postJson('/api/v1/admin/customer/customers', [
            'name'       => 'ZL. Chị Lan - Bình Dương',
            'brand_name' => 'Ship Coffee',
            'phone'      => '036.803.4219',
            'address'    => 'Thủ Dầu Một, Bình Dương',
            'note'       => 'Khách mua sỉ thường xuyên',
            'is_active'  => true,
            'last_order' => '2026-12-01 14:30:00',
        ], $this->token($admin));

        $res->assertCreated()
            ->assertJsonPath('data.brand_name', 'Ship Coffee');

        $this->getJson('/api/v1/admin/customer/customers?search=Ship+Coffee', $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.brand_name', 'Ship Coffee');

        $res->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.name', 'ZL. Chị Lan - Bình Dương')
            ->assertJsonPath('data.phone', '036.803.4219')
            ->assertJsonPath('data.address', 'Thủ Dầu Một, Bình Dương')
            ->assertJsonPath('data.note', 'Khách mua sỉ thường xuyên')
            ->assertJsonPath('data.is_active', true);

        $res->assertJsonStructure([
            'data' => [
                'id',
                'name',
                'phone',
                'address',
                'note',
                'is_active',
                'last_order',
                'created_at',
                'avatar_media_id',
                'avatar_url',
            ],
        ]);

        // Phone rỗng hoặc placeholder 0000000000 đều được chấp nhận theo dữ liệu mẫu
        $emptyPhoneRes = $this->postJson('/api/v1/admin/customer/customers', [
            'name'  => 'FB. Khách chưa có SĐT',
            'phone' => null,
        ], $this->token($admin));

        $emptyPhoneRes->assertCreated()
            ->assertJsonPath('data.phone', '')
            ->assertJsonPath('data.is_active', true);
    }

    public function test_store_validation_rejects_missing_name_or_excessive_lengths(): void
    {
        $admin = $this->admin();

        $res = $this->postJson('/api/v1/admin/customer/customers', [
            'name'       => '',
            'phone'      => str_repeat('1', 31),
            'last_order' => 'not-a-date',
        ], $this->token($admin));

        $res->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'phone', 'last_order']);
    }

    public function test_admin_can_list_search_filter_active_and_get_status_counts(): void
    {
        $admin = $this->admin();

        Customer::factory()->create([
            'name'      => 'Nguyễn Thị Hoa',
            'phone'     => '0901112233',
            'address'   => 'Quận 1, TP.HCM',
            'note'      => 'Khách ưu tiên giao sáng',
            'is_active' => true,
        ]);

        Customer::factory()->inactive()->create([
            'name'    => 'Trần Văn Hùng',
            'phone'   => '0398 032 457',
            'address' => 'Biên Hòa, Đồng Nai',
            'note'    => 'Tạm ngưng đặt hàng',
        ]);

        // Toàn bộ + KPI
        $allRes = $this->getJson('/api/v1/admin/customer/customers', $this->token($admin));
        $allRes->assertOk()
            ->assertJsonPath('data.itemsLength', 2)
            ->assertJsonPath('data.status_counts.all', 2)
            ->assertJsonPath('data.status_counts.active', 1)
            ->assertJsonPath('data.status_counts.inactive', 1);

        // Tìm theo ghi chú / địa chỉ / số điện thoại
        $searchRes = $this->getJson('/api/v1/admin/customer/customers?search=' . urlencode('Biên Hòa'), $this->token($admin));
        $searchRes->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.name', 'Trần Văn Hùng');

        // Lọc theo is_active = 0
        $inactiveRes = $this->getJson('/api/v1/admin/customer/customers?is_active=0', $this->token($admin));
        $inactiveRes->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.is_active', false);
    }

    public function test_admin_can_show_update_and_delete_customer(): void
    {
        $admin = $this->admin();
        $customer = Customer::factory()->create([
            'name'      => 'Khách hàng ban đầu',
            'phone'     => '0912345678',
            'is_active' => true,
        ]);

        $showRes = $this->getJson("/api/v1/admin/customer/customers/{$customer->id}", $this->token($admin));
        $showRes->assertOk()
            ->assertJsonPath('data.id', $customer->id)
            ->assertJsonPath('data.name', 'Khách hàng ban đầu');

        $updateRes = $this->putJson("/api/v1/admin/customer/customers/{$customer->id}", [
            'name'       => 'Khách hàng đã cập nhật',
            'phone'      => '0000000000',
            'note'       => 'Đã giao đơn mới',
            'is_active'  => false,
            'last_order' => '2026-12-08 09:15:00',
        ], $this->token($admin));

        $updateRes->assertOk()
            ->assertJsonPath('data.name', 'Khách hàng đã cập nhật')
            ->assertJsonPath('data.phone', '0000000000')
            ->assertJsonPath('data.note', 'Đã giao đơn mới')
            ->assertJsonPath('data.is_active', false);

        $deleteRes = $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($admin));
        $deleteRes->assertNoContent();

        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
    }

    public function test_permissions_are_enforced_on_customer_endpoints(): void
    {
        $customer = Customer::factory()->create();

        // Chưa đăng nhập -> 401
        $this->getJson('/api/v1/admin/customer/customers')->assertUnauthorized();

        // Chỉ có quyền xem -> không thể tạo, sửa, xóa
        $viewer = $this->admin(['customer.view']);

        $this->getJson('/api/v1/admin/customer/customers', $this->token($viewer))->assertOk();
        $this->postJson('/api/v1/admin/customer/customers', ['name' => 'Không được phép'], $this->token($viewer))->assertForbidden();
        $this->putJson("/api/v1/admin/customer/customers/{$customer->id}", ['name' => 'Không được phép'], $this->token($viewer))->assertForbidden();
        $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($viewer))->assertForbidden();
    }

    public function test_admin_can_attach_update_and_clear_customer_avatar_via_media_slot(): void
    {
        $admin = $this->admin();

        $avatar1 = MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'customers',
            'title'           => 'Avatar 1',
            'checksum_sha256' => hash('sha256', 'customer-avatar-1'),
            'created_by'      => $admin->id,
        ]);

        $avatar2 = MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'customers',
            'title'           => 'Avatar 2',
            'checksum_sha256' => hash('sha256', 'customer-avatar-2'),
            'created_by'      => $admin->id,
        ]);

        // Tạo khách hàng kèm avatar_media_id
        $createRes = $this->postJson('/api/v1/admin/customer/customers', [
            'name'            => 'Khách có Avatar',
            'avatar_media_id' => $avatar1->id,
        ], $this->token($admin));

        $createRes->assertCreated()
            ->assertJsonPath('data.avatar_media_id', $avatar1->id);

        $customerId = (int) $createRes->json('data.id');

        $this->assertDatabaseHas('media_asset_usages', [
            'media_asset_id' => $avatar1->id,
            'linkable_type'  => 'customer',
            'linkable_id'    => $customerId,
            'slot'           => 'customer.avatar',
        ]);

        // Đổi sang avatar 2
        $updateRes = $this->putJson("/api/v1/admin/customer/customers/{$customerId}", [
            'avatar_media_id' => $avatar2->id,
        ], $this->token($admin));

        $updateRes->assertOk()
            ->assertJsonPath('data.avatar_media_id', $avatar2->id);

        $this->assertDatabaseMissing('media_asset_usages', [
            'media_asset_id' => $avatar1->id,
            'linkable_type'  => 'customer',
            'linkable_id'    => $customerId,
        ]);

        // Gỡ avatar bằng null
        $clearRes = $this->putJson("/api/v1/admin/customer/customers/{$customerId}", [
            'avatar_media_id' => null,
        ], $this->token($admin));

        $clearRes->assertOk()
            ->assertJsonPath('data.avatar_media_id', null)
            ->assertJsonPath('data.avatar_url', null);

        $this->assertDatabaseMissing('media_asset_usages', [
            'linkable_type' => 'customer',
            'linkable_id'   => $customerId,
            'slot'          => 'customer.avatar',
        ]);
    }

    public function test_customer_exposes_orders_count_history_ai_include_and_blocks_delete_with_orders(): void
    {
        $admin = $this->admin();
        Permission::firstOrCreate(['name' => 'order.view', 'guard_name' => 'admin']);
        $admin->givePermissionTo('order.view');

        $customer = Customer::factory()->create([
            'name'      => 'Công ty Bao Bì Minh Tâm',
            'phone'     => '0911222333',
            'is_active' => true,
        ]);

        Order::query()->create([
            'order_code'     => 'ORD-CUST-001',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Completed->value,
            'payment_status' => OrderPaymentStatus::Paid->value,
            'subtotal'       => 1500000,
            'total_amount'   => 1500000,
            'paid_amount'    => 1500000,
        ]);
        Order::query()->create([
            'order_code'     => 'ORD-CUST-002',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Cancelled->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 500000,
            'total_amount'   => 500000,
            'paid_amount'    => 0,
        ]);

        // Danh sách Customer trả kèm orders_count và total_spent (không tính đơn đã hủy).
        $this->getJson('/api/v1/admin/customer/customers', $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.items.0.orders_count', 2)
            ->assertJsonPath('data.items.0.total_spent', 1500000);

        // Chi tiết Customer trả kèm mảng lịch sử `orders`.
        $this->getJson("/api/v1/admin/customer/customers/{$customer->id}", $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.orders_count', 2)
            ->assertJsonPath('data.total_spent', 1500000)
            ->assertJsonCount(2, 'data.orders')
            ->assertJsonPath('data.orders.0.order_code', 'ORD-CUST-002');

        // AI query_data hỗ trợ đọc `orders_count` và `includes: ['orders']` trên entity `customer`.
        $tool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $ctx = new AgentExecutionContext(
            userId: $admin->id,
            variables: ['allowed_query_entities' => ['customer']],
        );
        $aiRes = json_decode($tool->execute([
            'entity'   => 'customer',
            'id'       => $customer->id,
            'fields'   => ['id', 'name', 'orders_count'],
            'includes' => ['orders'],
        ], $ctx), true);
        $this->assertTrue($aiRes['ok'] ?? false);
        $this->assertSame(2, $aiRes['items'][0]['orders_count'] ?? null);
        $this->assertCount(2, $aiRes['items'][0]['orders'] ?? []);

        // Chặn xóa khách hàng khi còn đơn completed chưa giao (chưa có phiếu giao `delivered`) -> 422.
        $this->getJson('/api/v1/admin/customer/customers', $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.items.0.active_orders_count', 1)
            ->assertJsonPath('data.items.0.linked_chats_count', 0)
            ->assertJsonPath('data.items.0.can_delete', false);

        $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($admin))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer']);
    }

    public function test_customer_can_delete_with_only_cancelled_orders_and_purges_linked_records(): void
    {
        $admin = $this->admin();

        $customer = Customer::factory()->create([
            'name'      => 'Khách Test Xóa',
            'phone'     => '0988777666',
            'is_active' => true,
        ]);

        $order = Order::query()->create([
            'order_code'     => 'ORD-DEL-001',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Cancelled->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 100000,
            'total_amount'   => 100000,
            'paid_amount'    => 0,
        ]);

        $payment = \Modules\Payment\Models\Payment::query()->create([
            'payment_code'     => 'PAY-DEL-001',
            'order_id'         => $order->id,
            'customer_id'      => $customer->id,
            'transaction_type' => 'payment',
            'method'           => 'bank_transfer',
            'amount'           => 50000,
            'status'           => 'confirmed',
        ]);

        $shipment = \Modules\Shipping\Models\Shipment::query()->create([
            'shipment_code'   => 'SHP-DEL-001',
            'shipment_type'   => 'direct_order',
            'customer_id'     => $customer->id,
            'order_id'        => $order->id,
            'shipping_method' => 'express',
            'status'          => 'cancelled',
        ]);

        $this->getJson('/api/v1/admin/customer/customers', $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.items.0.active_orders_count', 0)
            ->assertJsonPath('data.items.0.linked_chats_count', 0)
            ->assertJsonPath('data.items.0.can_delete', true);

        $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($admin))
            ->assertNoContent();

        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
        $this->assertSoftDeleted('orders', ['id' => $order->id]);
        $this->assertSoftDeleted('payments', ['id' => $payment->id]);
        $this->assertSoftDeleted('shipments', ['id' => $shipment->id]);
    }

    public function test_customer_blocks_delete_when_linked_to_inbox_chat_or_active_order(): void
    {
        $admin = $this->admin();

        $customerWithChat = Customer::factory()->create([
            'name'  => 'Khách Có Box Chat',
            'phone' => '0977111222',
        ]);

        $channel = \Modules\OmniInbox\Models\InboxChannel::query()->create([
            'code'                => 'zalo-test-del',
            'name'                => 'Zalo Test',
            'platform'            => 'zalo_personal',
            'external_channel_id' => 'ext-chan-del-1',
            'is_active'           => true,
        ]);

        \Modules\OmniInbox\Models\InboxContact::query()->create([
            'inbox_channel_id' => $channel->id,
            'platform'         => 'zalo_personal',
            'external_user_id' => 'ext-user-del-1',
            'display_name'     => 'Zalo User',
            'customer_id'      => $customerWithChat->id,
        ]);

        $this->getJson("/api/v1/admin/customer/customers/{$customerWithChat->id}", $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.linked_chats_count', 1)
            ->assertJsonPath('data.can_delete', false);

        $this->deleteJson("/api/v1/admin/customer/customers/{$customerWithChat->id}", [], $this->token($admin))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer']);

        $customerWithDraft = Customer::factory()->create([
            'name'  => 'Khách Có Đơn Nháp',
            'phone' => '0977333444',
        ]);
        Order::query()->create([
            'order_code'     => 'ORD-DRAFT-DEL-001',
            'customer_id'    => $customerWithDraft->id,
            'status'         => OrderStatus::Draft->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 50000,
            'total_amount'   => 50000,
            'paid_amount'    => 0,
        ]);

        $this->getJson("/api/v1/admin/customer/customers/{$customerWithDraft->id}", $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.active_orders_count', 1)
            ->assertJsonPath('data.can_delete', false);

        $this->deleteJson("/api/v1/admin/customer/customers/{$customerWithDraft->id}", [], $this->token($admin))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer']);
    }

    public function test_customer_can_delete_with_completed_delivered_order_and_purges_customer_stock(): void
    {
        $admin = $this->admin();

        $customer = Customer::factory()->create([
            'name'  => 'Khách Hoàn Thành Đã Giao',
            'phone' => '0966555444',
        ]);

        $order = Order::query()->create([
            'order_code'     => 'ORD-DONE-001',
            'customer_id'    => $customer->id,
            'status'         => OrderStatus::Completed->value,
            'payment_status' => OrderPaymentStatus::Paid->value,
            'subtotal'       => 200000,
            'total_amount'   => 200000,
            'paid_amount'    => 200000,
        ]);

        $orderItem = \Modules\Order\Models\OrderItem::query()->create([
            'order_id'     => $order->id,
            'product_name' => 'Ly nhựa 500ml',
            'quantity'     => 100,
            'unit_price'   => 2000,
            'line_total'   => 200000,
        ]);

        $shipment = \Modules\Shipping\Models\Shipment::query()->create([
            'shipment_code'   => 'SHP-DONE-001',
            'shipment_type'   => 'direct_order',
            'customer_id'     => $customer->id,
            'order_id'        => $order->id,
            'shipping_method' => 'express',
            'status'          => 'delivered',
        ]);

        $stock = \Modules\CustomerStock\Models\CustomerStock::query()->create([
            'customer_id'   => $customer->id,
            'order_id'      => $order->id,
            'order_item_id' => $orderItem->id,
            'product_name'  => 'Ly nhựa 500ml',
            'unit'          => 'cái',
            'initial_qty'   => 100,
            'delivered_qty' => 100,
            'remaining_qty' => 0,
            'status'        => 'depleted',
        ]);

        $this->getJson("/api/v1/admin/customer/customers/{$customer->id}", $this->token($admin))
            ->assertOk()
            ->assertJsonPath('data.active_orders_count', 0)
            ->assertJsonPath('data.can_delete', true);

        $this->deleteJson("/api/v1/admin/customer/customers/{$customer->id}", [], $this->token($admin))
            ->assertNoContent();

        $this->assertDatabaseMissing('customers', ['id' => $customer->id]);
        $this->assertSoftDeleted('orders', ['id' => $order->id]);
        $this->assertSoftDeleted('shipments', ['id' => $shipment->id]);
        $this->assertSoftDeleted('customer_stocks', ['id' => $stock->id]);
    }
}
