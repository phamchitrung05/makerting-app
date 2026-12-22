<?php

namespace Modules\Order\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Models\Customer;
use Modules\Identity\Models\User;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh Bulk Action `print` (`mode: 'client'`)
 * và API + Signed Web Route in hàng loạt cho module Order.
 * =====================================================================
 */
class OrderBulkPrintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::firstOrCreate(['name' => 'order.view', 'guard_name' => 'admin']);
    }

    private function admin(array $perms = ['order.view']): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Order Print Admin {$seq}",
            'email'    => "order-print-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function makeOrder(Customer $customer, string $code, string $status = OrderStatus::Pending->value): Order
    {
        return Order::query()->create([
            'order_code'     => $code,
            'customer_id'    => $customer->id,
            'status'         => $status,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 100000,
            'total_amount'   => 100000,
        ]);
    }

    public function test_order_table_schema_registers_only_print_client_bulk_action(): void
    {
        $viewer = $this->admin(['order.view']);

        $res = $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/order')
            ->assertOk();

        $bulkActions = $res->json('data.bulk_actions');
        $this->assertCount(1, $bulkActions);
        $this->assertSame('print', $bulkActions[0]['key']);
        $this->assertSame('client', $bulkActions[0]['mode']);
        $this->assertSame('In hàng loạt', $bulkActions[0]['label']);

        // Gọi trực tiếp endpoint bulk của Core với action client phải bị chặn 422.
        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/core/tables/order/bulk', [
                'action' => 'print',
                'ids'    => [1],
            ])
            ->assertUnprocessable();
    }

    public function test_print_batch_requires_permission_and_validates_ids(): void
    {
        $noPerm = $this->admin([]);
        $viewer = $this->admin(['order.view']);

        $this->actingAs($noPerm, 'sanctum')
            ->postJson('/api/v1/admin/order/orders/print-batch', ['ids' => [1]])
            ->assertForbidden();

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/order/orders/print-batch', ['ids' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/order/orders/print-batch', ['ids' => [1, 1]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids.0', 'ids.1']);

        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/order/orders/print-batch', ['ids' => range(1, 51)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['ids']);
    }

    public function test_print_batch_generates_signed_url_skips_cancelled_and_renders_all_printable_orders(): void
    {
        $viewer = $this->admin(['order.view']);
        $customer = Customer::query()->create(['name' => 'Khách In Hàng Loạt', 'phone' => '0909888777', 'is_active' => true]);

        $orderA = $this->makeOrder($customer, 'ORD-PRINT-001', OrderStatus::Pending->value);
        $orderCancelled = $this->makeOrder($customer, 'ORD-PRINT-002', OrderStatus::Cancelled->value);
        $orderB = $this->makeOrder($customer, 'ORD-PRINT-003', OrderStatus::Completed->value);

        // Nếu chỉ chọn đơn đã hủy -> trả 422.
        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/order/orders/print-batch', [
                'ids' => [$orderCancelled->id],
            ])
            ->assertUnprocessable();

        // Chọn cả 3 đơn -> bỏ qua đơn hủy, cấp Signed URL cho 2 đơn hợp lệ.
        $batchRes = $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/order/orders/print-batch', [
                'ids' => [$orderB->id, $orderCancelled->id, $orderA->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.printed_count', 2)
            ->assertJsonPath('data.skipped_cancelled_count', 1)
            ->assertJsonPath('data.skipped_missing_count', 0);

        $printUrl = $batchRes->json('data.print_url');
        $this->assertNotEmpty($printUrl);

        // Truy cập không có chữ ký bị chặn 403.
        $this->get('/orders/print-batch?ids=' . $orderA->id)
            ->assertForbidden();

        // Truy cập bằng Signed URL render đầy đủ 2 đơn, giữ đúng thứ tự và loại bỏ đơn đã hủy.
        $htmlRes = $this->get($printUrl)
            ->assertOk();

        $html = $htmlRes->getContent();
        $this->assertStringContainsString('In 2 đơn hàng', $html);
        $this->assertStringContainsString('ORD-PRINT-003', $html);
        $this->assertStringContainsString('ORD-PRINT-001', $html);
        $this->assertStringNotContainsString('ORD-PRINT-002', $html);
        $this->assertLessThan(strpos($html, 'ORD-PRINT-001'), strpos($html, 'ORD-PRINT-003'));
    }
}
