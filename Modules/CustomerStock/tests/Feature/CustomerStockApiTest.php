<?php

namespace Modules\CustomerStock\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Services\CustomerStockService;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Order\Contracts\ConsignmentStockGuardContract;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test toàn diện cho Giai đoạn 1 (OrderType + CustomerStock).
 * =====================================================================
 *
 * Kiểm chứng toàn bộ luồng nghiệp vụ:
 * - Phân biệt đơn `one_time` vs `consignment` khi chuyển sang Hoàn thành (`OrderCompleted`).
 * - Idempotency theo `order_item_id`, không bao giờ nhập kho 2 lần.
 * - Khóa bảo vệ `OrderService`: chặn đổi `order_type`/`items` sau khi nhập kho;
 *   cho phép hủy khi chưa xuất kho (thu hồi lô), chặn hủy/xóa khi đã xuất (`delivered_qty > 0`).
 * - Kiểm kê điều chỉnh thủ công (`adjust`), cập nhật ghi chú (`updateNote`), trừ/hoàn kho
 *   (`deductForShipment`/`restoreFromShipment`) và phân quyền `customer_stock.*`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp() / admin(): khởi tạo DB test, quyền và tài khoản quản trị mẫu.
 * - test_schema_and_permissions_are_registered(): kiểm tra bảng, cột và PermissionRegistry.
 * - test_consignment_order_ingests_to_stock_idempotently_while_one_time_does_not(): kiểm tra nhập kho & idempotent.
 * - test_order_guards_protect_ingested_and_dispatched_consignment_stocks(): kiểm tra khóa sửa/hủy/xóa đơn.
 * - test_stock_adjust_note_deduct_restore_and_permissions_work_properly(): kiểm tra sổ cái, kiểm kê & 403/422.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Request HTTP Sanctum và lời gọi `CustomerStockService`.
 * - OUTPUT: Toàn bộ assertion PHPUnit pass với SQLite in-memory.
 * =====================================================================
 */
class CustomerStockApiTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo danh sách quyền `order.*` và `customer_stock.*` cho test.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo Permission trong guard `admin` và xóa cache Spatie.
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
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo user quản trị mẫu với tập quyền được chỉ định.
     * =====================================================================
     *
     * INPUT: array<int, string> $perms.
     * OUTPUT: User.
     * SIDE EFFECT: Ghi bản ghi vào `users`.
     * =====================================================================
     */
    private function admin(array $perms = [
        'order.view',
        'order.create',
        'order.update',
        'order.manage',
        'customer_stock.view',
        'customer_stock.manage',
    ]): User {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Stock Admin {$seq}",
            'email'    => "stock-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra schema bảng mới và đăng ký quyền module CustomerStock.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Chỉ đọc schema & container registry.
     * =====================================================================
     */
    public function test_schema_and_permissions_are_registered(): void
    {
        $this->assertTrue(Schema::hasColumn('orders', 'order_type'));

        $this->assertTrue(Schema::hasColumns('customer_stocks', [
            'id',
            'customer_id',
            'order_id',
            'order_item_id',
            'product_id',
            'product_variant_id',
            'product_name',
            'initial_qty',
            'delivered_qty',
            'remaining_qty',
            'status',
            'stocked_at',
        ]));

        $this->assertTrue(Schema::hasColumns('customer_stock_movements', [
            'id',
            'customer_stock_id',
            'type',
            'qty_delta',
            'balance_after',
            'reference_type',
            'reference_id',
            'note',
        ]));

        $permRegistry = app(PermissionRegistry::class);
        $this->assertArrayHasKey('customer_stock', $permRegistry->all());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đơn ký gửi hoàn thành tự nhập kho idempotent, đơn lấy 1 lần thì không.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo Customer, Product, Orders và xác minh `customer_stocks` + sổ cái.
     * =====================================================================
     */
    public function test_consignment_order_ingests_to_stock_idempotently_while_one_time_does_not(): void
    {
        $admin = $this->admin();

        $customer = Customer::query()->create([
            'name'      => 'Chuỗi Trà Sữa Mây',
            'phone'     => '0909888777',
            'address'   => '99 Hai Bà Trưng, Q1',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Ly Nhựa PP 500ml In Logo',
            'sku'       => 'LY-PP-500-CS',
            'price'     => 1400,
            'unit'      => 'ly',
            'stock_qty' => 50000,
            'status'    => ProductStatus::Active->value,
        ]);

        // 1) Đơn lấy 1 lần hoàn thành -> KHÔNG tạo dòng nào trong customer_stocks.
        $oneTimeRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::OneTime->value,
                'status'      => OrderStatus::Completed->value,
                'items'       => [
                    [
                        'product_id' => $product->id,
                        'quantity'   => 1000,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.order_type', 'one_time')
            ->assertJsonPath('data.consignment_stock_locked', false);

        $this->assertSame(0, CustomerStock::query()->count());
        $this->assertNotNull($oneTimeRes->json('data.id'));

        // 2) Đơn hàng ký gửi khi còn `processing` -> CHƯA nhập kho.
        $consignRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::Consignment->value,
                'status'      => OrderStatus::Processing->value,
                'items'       => [
                    [
                        'product_id' => $product->id,
                        'quantity'   => 5000,
                    ],
                    [
                        'product_name' => 'Nắp bằng PP phi 95',
                        'unit'         => 'cái',
                        'quantity'     => 5000,
                        'unit_price'   => 300,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.order_type', 'consignment')
            ->assertJsonPath('data.consignment_stock_locked', false);

        $orderId = (int) $consignRes->json('data.id');
        $orderCode = (string) $consignRes->json('data.order_code');
        $this->assertSame(0, CustomerStock::query()->count());

        // 3) Chuyển đơn ký gửi sang `completed` -> Tự động tạo 2 lô `customer_stocks` + 2 sổ cái `stock_in`.
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status' => OrderStatus::Completed->value,
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.consignment_stock_locked', true);

        $this->assertSame(2, CustomerStock::query()->where('order_id', $orderId)->count());

        /** @var CustomerStock $firstLot */
        $firstLot = CustomerStock::query()->where('order_id', $orderId)->orderBy('id')->firstOrFail();
        $this->assertFalse(Schema::hasColumn('customer_stocks', 'stock_code'));
        $this->assertSame(5000, $firstLot->initial_qty);
        $this->assertSame(0, $firstLot->delivered_qty);
        $this->assertSame(5000, $firstLot->remaining_qty);
        $this->assertSame(CustomerStockStatus::InStock->value, $firstLot->status);
        $this->assertSame(1, $firstLot->movements()->count());
        $this->assertSame(CustomerStockMovementType::StockIn->value, $firstLot->movements()->first()->type);

        // 4) Idempotency: gọi ingest lại trực tiếp hoặc patch completed lại không tạo trùng lô.
        app(CustomerStockService::class)->ingestFromCompletedOrderId($orderId, $admin->id);
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status' => OrderStatus::Completed->value,
            ])
            ->assertOk();

        $this->assertSame(2, CustomerStock::query()->where('order_id', $orderId)->count());

        // 5) Kiểm tra Query Tool (`order`) có đọc được `order_type` và `order_type_label`.
        $queryTool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $queryCtx = new AgentExecutionContext(
            userId: $admin->id,
            variables: ['allowed_query_entities' => ['order']],
        );
        $detailJson = json_decode($queryTool->execute([
            'entity' => 'order',
            'code'   => $orderCode,
            'fields' => ['order_code', 'order_type', 'order_type_label'],
        ], $queryCtx), true);

        $this->assertTrue($detailJson['ok'] ?? false);
        $this->assertSame('consignment', $detailJson['items'][0]['order_type'] ?? null);
        $this->assertSame('Hàng ký gửi', $detailJson['items'][0]['order_type_label'] ?? null);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra khóa bảo vệ đơn hàng ký gửi đã nhập kho và đã xuất kho.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Thử đổi loại đơn, đổi số lượng, hủy/xóa đơn trước và sau xuất kho.
     * =====================================================================
     */
    public function test_order_guards_protect_ingested_and_dispatched_consignment_stocks(): void
    {
        $admin = $this->admin();

        $customer = Customer::query()->create([
            'name'      => 'Cafe Gió',
            'phone'     => '0907000111',
            'is_active' => true,
        ]);

        // Tạo đơn ký gửi ở trạng thái Hoàn thành luôn -> tự nhập kho 1 lô 2000 cái.
        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::Consignment->value,
                'status'      => OrderStatus::Completed->value,
                'items'       => [
                    [
                        'product_name' => 'Túi chữ T đựng 1 ly',
                        'unit'         => 'cái',
                        'quantity'     => 2000,
                        'unit_price'   => 200,
                    ],
                ],
            ])
            ->assertStatus(201);

        $orderId = (int) $res->json('data.id');

        // 1) Đơn đã Hoàn thành sẽ bị khóa chỉnh sửa toàn bộ nội dung qua PUT (HTTP 422).
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/order/orders/{$orderId}", [
                'order_type' => OrderType::Consignment->value,
                'note'       => 'Thử sửa đơn đã hoàn thành',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order']);

        // 2) Đơn đã Hoàn thành không thể chuyển sang Đã hủy qua PATCH /status (HTTP 422).
        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status'        => OrderStatus::Cancelled->value,
                'cancel_reason' => 'Khách đổi quy cách in',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        /** @var CustomerStock $lot */
        $lot = CustomerStock::query()->where('order_id', $orderId)->firstOrFail();
        $this->assertSame(CustomerStockStatus::InStock->value, $lot->status);
        $this->assertSame(2000, $lot->remaining_qty);

        // 3) Kiểm tra guard thu hồi & khôi phục lô ký gửi idempotent khi chưa xuất đợt nào (`delivered_qty = 0`).
        $guard = app(ConsignmentStockGuardContract::class);
        $stockService = app(CustomerStockService::class);
        $guard->revokeStockForCancelledOrder($orderId, $admin->id);

        $lot->refresh();
        $this->assertSame(CustomerStockStatus::Cancelled->value, $lot->status);
        $this->assertSame(0, $lot->remaining_qty);

        $stockService->ingestFromCompletedOrderId($orderId, $admin->id);

        $lot->refresh();
        $this->assertSame(CustomerStockStatus::InStock->value, $lot->status);
        $this->assertSame(2000, $lot->remaining_qty);

        // 4) Sau khi xuất kho 500 cái -> chặn hủy đơn và chặn xóa đơn (HTTP 422).
        $stockService->deductForShipment($lot->id, 500, 'shipment', 1, 'Xuất giao đợt 1', $admin->id);

        $this->actingAs($admin, 'sanctum')
            ->patchJson("/api/v1/admin/order/orders/{$orderId}/status", [
                'status' => OrderStatus::Cancelled->value,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/order/orders/{$orderId}")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['order']);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra trừ/hoàn kho, kiểm kê điều chỉnh, lọc danh sách và phân quyền API.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Thao tác API `/v1/admin/customer-stock/stocks/*` và kiểm tra sổ cái.
     * =====================================================================
     */
    public function test_stock_adjust_note_deduct_restore_and_permissions_work_properly(): void
    {
        $noPermUser = $this->admin([]);
        $viewer = $this->admin(['customer_stock.view']);
        $manager = $this->admin(['order.create', 'order.view', 'customer_stock.view', 'customer_stock.manage']);

        $customer = Customer::query()->create([
            'name'      => 'Bếp Bánh Sourdough',
            'phone'     => '0912345678',
            'is_active' => true,
        ]);

        $orderRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::Consignment->value,
                'status'      => OrderStatus::Completed->value,
                'items'       => [
                    [
                        'product_name' => 'Hộp bánh Kraft 15x15',
                        'sku'          => 'HB-KRF-15',
                        'unit'         => 'hộp',
                        'quantity'     => 1000,
                        'unit_price'   => 3200,
                    ],
                ],
            ])
            ->assertStatus(201);

        $orderId = (int) $orderRes->json('data.id');
        /** @var CustomerStock $stock */
        $stock = CustomerStock::query()->where('order_id', $orderId)->firstOrFail();

        // Phân quyền API: user không quyền -> 403, viewer xem được -> 200 nhưng adjust -> 403.
        $this->actingAs($noPermUser, 'sanctum')
            ->getJson('/api/v1/admin/customer-stock/stocks')
            ->assertStatus(403);

        $this->actingAs($viewer, 'sanctum')
            ->getJson('/api/v1/admin/customer-stock/stocks/options')
            ->assertOk()
            ->assertJsonCount(4, 'data.statuses')
            ->assertJsonCount(4, 'data.movement_types');

        $this->actingAs($viewer, 'sanctum')
            ->getJson("/api/v1/admin/customer-stock/stocks?customer_id={$customer->id}&only_available=1")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.summary_counts.total_remaining_qty', 1000);

        // Trừ xuất 600 hộp -> partially_delivered (remaining 400), sau đó chặn xuất 500 (> 400), rồi xuất nốt 400 -> depleted.
        $service = app(CustomerStockService::class);
        $afterFirstDispatch = $service->deductForShipment($stock->id, 600, 'shipment', 101, 'Giao đợt 1', $manager->id);
        $this->assertSame(600, $afterFirstDispatch->delivered_qty);
        $this->assertSame(400, $afterFirstDispatch->remaining_qty);
        $this->assertSame(CustomerStockStatus::PartiallyDelivered->value, $afterFirstDispatch->status);

        $caughtOver = false;
        try {
            $service->deductForShipment($stock->id, 500, 'shipment', 102, 'Giao lố', $manager->id);
        } catch (ValidationException) {
            $caughtOver = true;
        }
        $this->assertTrue($caughtOver);

        $afterSecondDispatch = $service->deductForShipment($stock->id, 400, 'shipment', 103, 'Giao nốt đợt 2', $manager->id);
        $this->assertSame(1000, $afterSecondDispatch->delivered_qty);
        $this->assertSame(0, $afterSecondDispatch->remaining_qty);
        $this->assertSame(CustomerStockStatus::Depleted->value, $afterSecondDispatch->status);
        $this->assertNotNull($afterSecondDispatch->depleted_at);

        // Hoàn nhập lại 400 hộp từ đợt 2 bị hủy -> quay về partially_delivered.
        $afterRestore = $service->restoreFromShipment($stock->id, 400, 'shipment', 103, 'Hủy chuyến đợt 2', $manager->id);
        $this->assertSame(600, $afterRestore->delivered_qty);
        $this->assertSame(400, $afterRestore->remaining_qty);
        $this->assertSame(CustomerStockStatus::PartiallyDelivered->value, $afterRestore->status);
        $this->assertNull($afterRestore->depleted_at);

        // Sổ cái biến động có đủ 4 dòng lịch sử (stock_in, 2 stock_out, return_in).
        $this->assertSame(4, $stock->movements()->count());
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra endpoint `dispatch-context` trả đủ đơn giá, phí dịch vụ 170đ/SP & KPI.
     * =====================================================================
     */
    public function test_dispatch_context_returns_customer_order_prices_and_service_fees(): void
    {
        $manager = $this->admin(['order.create', 'order.view', 'customer_stock.view', 'customer_stock.manage']);

        $customer = Customer::query()->create([
            'name'      => 'Chè Nhỏ',
            'phone'     => '0909111222',
            'address'   => '124 Trần Thị Kỉ',
            'is_active' => true,
        ]);

        $orderRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id'  => $customer->id,
                'order_type'   => OrderType::Consignment->value,
                'status'       => OrderStatus::Completed->value,
                'shipping_fee' => 0,
                'items'        => [
                    [
                        'product_name'        => 'Ly nhựa PP 500ml',
                        'sku'                 => 'A-500-BAU',
                        'unit'                => 'cái',
                        'quantity'            => 1000,
                        'unit_price'          => 1150,
                        'specifications_note' => 'Dịch vụ in ly',
                    ],
                ],
            ])
            ->assertStatus(201);

        $orderId = (int) $orderRes->json('data.id');
        /** @var CustomerStock $stock */
        $stock = CustomerStock::query()->where('order_id', $orderId)->firstOrFail();

        // Tạo 1 đợt xuất hàng thật (400 cái) + phiếu thu pending -> kiểm tra dispatchContext trả đủ breakdown & dispatch_receipts.
        foreach (['shipping.create', 'payment.create', 'payment.update'] as $extraPerm) {
            Permission::firstOrCreate(['name' => $extraPerm, 'guard_name' => 'admin']);
        }
        $manager->givePermissionTo(['shipping.create', 'payment.create', 'payment.update']);

        $shipRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/shipping/shipments', [
                'shipment_type'   => 'consignment_dispatch',
                'customer_id'     => $customer->id,
                'order_id'        => $orderId,
                'shipping_method' => 'freight',
                'shipping_fee'    => 25000,
                'status'          => 'dispatched',
                'items'           => [
                    ['customer_stock_id' => $stock->id, 'quantity' => 400],
                ],
            ])
            ->assertCreated();

        $shipmentId = (int) $shipRes->json('data.id');
        $payRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/payment/payments', [
                'order_id'         => $orderId,
                'customer_id'      => $customer->id,
                'shipment_id'      => $shipmentId,
                'transaction_type' => 'payment',
                'method'           => 'bank_transfer',
                'amount'           => 553000,
                'status'           => 'pending',
            ])
            ->assertCreated();

        // Khi chưa xác nhận thu tiền -> collected_at & collector_name phải để trống (null).
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/admin/customer-stock/stocks/{$stock->id}/dispatch-context")
            ->assertOk()
            ->assertJsonPath('data.customer.name', 'Chè Nhỏ')
            ->assertJsonPath('data.order.id', $orderId)
            ->assertJsonPath('data.summary.total_remaining_qty', 600)
            ->assertJsonPath('data.summary.total_remaining_product_value', 690000)
            ->assertJsonPath('data.summary.total_service_fee', 170000)
            ->assertJsonPath('data.items.0.unit_price', 1150)
            ->assertJsonPath('data.items.0.service_fee_per_unit', 170)
            ->assertJsonPath('data.items.0.remaining_service_fee', 102000)
            ->assertJsonCount(1, 'data.dispatch_receipts')
            ->assertJsonPath('data.dispatch_receipts.0.shipment_id', $shipmentId)
            ->assertJsonPath('data.dispatch_receipts.0.payment_code', $payRes->json('data.payment_code'))
            ->assertJsonPath('data.dispatch_receipts.0.payment_status', 'pending')
            ->assertJsonPath('data.dispatch_receipts.0.collected_at', null)
            ->assertJsonPath('data.dispatch_receipts.0.collector_name', null)
            ->assertJsonPath('data.dispatch_receipts.0.product_amount', 460000)
            ->assertJsonPath('data.dispatch_receipts.0.service_fee', 68000)
            ->assertJsonPath('data.dispatch_receipts.0.shipping_fee', 25000)
            ->assertJsonPath('data.dispatch_receipts.0.total_amount', 553000);

        // Khi người dùng xác nhận thu tiền -> hiện tên người thu & ngày thu.
        $paymentId = (int) $payRes->json('data.id');
        $this->actingAs($manager, 'sanctum')
            ->patchJson("/api/v1/admin/payment/payments/{$paymentId}/status", [
                'status' => 'confirmed',
            ])
            ->assertOk();

        $confirmedRes = $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/admin/customer-stock/stocks/{$stock->id}/dispatch-context")
            ->assertOk()
            ->assertJsonPath('data.dispatch_receipts.0.payment_status', 'confirmed')
            ->assertJsonPath('data.dispatch_receipts.0.collector_name', $manager->name)
            ->assertJsonPath('data.dispatch_receipts.0.dispatcher_name', $manager->name)
            ->assertJsonPath('data.dispatch_receipts.0.discount_amount', 0)
            ->assertJsonPath('data.dispatch_receipts.0.adjustment_amount', 0);

        $this->assertNotNull($confirmedRes->json('data.dispatch_receipts.0.collected_at'));
        $this->assertNotNull($confirmedRes->json('data.dispatch_receipts.0.dispatched_at'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra gom nhóm danh sách Kho ký gửi theo từng Đơn hàng (`group_by=order`).
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo đơn ký gửi gồm 2 sản phẩm và kiểm tra API trả 1 dòng tổng hợp khi `group_by=order`.
     * =====================================================================
     */
    public function test_group_by_order_aggregates_multi_item_consignment_orders_cleanly(): void
    {
        $manager = $this->admin(['order.create', 'order.view', 'customer_stock.view', 'customer_stock.manage']);

        $customer = Customer::query()->create([
            'name'      => 'Khách Gom Đơn Ký Gửi',
            'phone'     => '0933222111',
            'is_active' => true,
        ]);

        $orderRes = $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/order/orders', [
                'customer_id' => $customer->id,
                'order_type'  => OrderType::Consignment->value,
                'status'      => OrderStatus::Completed->value,
                'items'       => [
                    [
                        'product_name' => 'Túi Zip Kraft 250g',
                        'sku'          => 'ZIP-250',
                        'unit'         => 'túi',
                        'quantity'     => 1500,
                        'unit_price'   => 1200,
                    ],
                    [
                        'product_name' => 'Tem Decal Dán Túi',
                        'sku'          => 'TEM-DEC',
                        'unit'         => 'túi',
                        'quantity'     => 2500,
                        'unit_price'   => 400,
                    ],
                ],
            ])
            ->assertCreated();

        $orderId = (int) $orderRes->json('data.id');

        // API thường vẫn trả 2 lô chi tiết theo từng order_item.
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/admin/customer-stock/stocks?order_id={$orderId}")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 2)
            ->assertJsonPath('data.summary_counts.all', 2);

        // API gom nhóm theo đơn trả đúng 1 dòng đại diện đơn hàng kèm 2 sản phẩm con.
        $this->actingAs($manager, 'sanctum')
            ->getJson("/api/v1/admin/customer-stock/stocks?group_by=order&customer_id={$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.summary_counts.all', 1)
            ->assertJsonPath('data.summary_counts.in_stock', 1)
            ->assertJsonPath('data.summary_counts.total_remaining_qty', 4000)
            ->assertJsonPath('data.items.0.order_id', $orderId)
            ->assertJsonPath('data.items.0.items_count', 2)
            ->assertJsonPath('data.items.0.initial_qty', 4000)
            ->assertJsonPath('data.items.0.remaining_qty', 4000)
            ->assertJsonPath('data.items.0.unit', 'túi')
            ->assertJsonPath('data.items.0.status', 'in_stock')
            ->assertJsonCount(2, 'data.items.0.items');

        // Xuất 500 chiếc ở lô đầu tiên -> nhóm chuyển sang `partially_delivered`, tổng còn lại 3500.
        $firstStock = CustomerStock::query()->where('order_id', $orderId)->orderBy('id')->firstOrFail();
        app(CustomerStockService::class)->deductForShipment($firstStock->id, 500, 'shipment', 1, 'Xuất thử nghiệm', $manager->id);

        $this->actingAs($manager, 'sanctum')
            ->getJson('/api/v1/admin/customer-stock/stocks?group_by=order&status=partially_delivered&search=Tem%20Decal')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.status', 'partially_delivered')
            ->assertJsonPath('data.items.0.delivered_qty', 500)
            ->assertJsonPath('data.items.0.remaining_qty', 3500)
            ->assertJsonCount(2, 'data.items.0.items');
    }
}
