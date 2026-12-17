<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Ai\Presets\CentralAssistantPreset;
use Modules\AiAgentStudio\Ai\Tools\ExecutiveSummaryTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Models\AiAgent;
use Modules\AiAgentStudio\Services\AgentPresetSyncService;
use Modules\AiAgentStudio\Services\AgentSkillSyncService;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\ReportMetricRegistryContract;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Identity\Models\User;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test tích hợp AI Giai đoạn 4
 * (`CustomerStock`, `Shipping`, `Payment` <-> `AiAgentStudio`).
 * =====================================================================
 *
 * Kiểm chứng đầu cuối toàn bộ tích hợp AI:
 * - 3 `QueryableEntity` (`customer_stock`, `shipping`, `payment`) và 3
 *   `ReportMetricProvider` đăng ký đầy đủ vào Registry qua `RegisterAiStudio`.
 * - `QuerySystemDataTool` (`studio.query_data`) tra cứu chính xác tồn kho ký gửi,
 *   các đợt giao hàng & lịch sử thanh toán, đồng thời khóa chặt quyền Spatie
 *   và `allowed_query_entities`.
 * - `ExecutiveSummaryTool` (`studio.executive_summary`) tổng hợp chuẩn xác
 *   số liệu `COUNT`/`SUM` của 3 module mới và bảo vệ phân quyền từng section.
 * - Đồng bộ `CentralAssistantPreset` & `SalesConsultantPreset` mang đủ 3 entity mới.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu Order ký gửi + CustomerStock + Shipment + Payment giả lập.
 * - OUTPUT: Toàn bộ assertion PHPUnit pass.
 * =====================================================================
 */
class CommerceAiIntegrationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo tập quyền Spatie cho toàn bộ các module thương mại & AI.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: void.
     * SIDE EFFECT: Tạo quyền guard `admin` và reset cache Spatie.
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
            'shipping.view',
            'shipping.create',
            'shipping.manage',
            'payment.view',
            'payment.create',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tạo user mẫu với tập quyền chỉ định.
     * =====================================================================
     *
     * INPUT: array $permissions.
     * OUTPUT: User.
     * SIDE EFFECT: Tạo bản ghi `users` và gán quyền.
     * =====================================================================
     */
    private function makeUser(array $permissions): User
    {
        $user = User::query()->create([
            'name'      => 'AI Stage 4 Tester',
            'email'     => 'stage4-' . uniqid() . '@example.com',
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
     * CHỨC NĂNG: Tạo dữ liệu mẫu liên hoàn (Order ký gửi -> CustomerStock -> Shipment -> Payment).
     * =====================================================================
     *
     * INPUT: User $user.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Ghi `customers`, `products`, `orders`, `customer_stocks`, `shipments`, `payments`.
     * =====================================================================
     */
    private function seedFullCommerceScenario(User $user): array
    {
        $customer = Customer::query()->create([
            'name'      => 'Xưởng Trà Sữa An Nhiên',
            'phone'     => '0912345678',
            'address'   => '88 Cách Mạng Tháng 8, Q3',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'name'      => 'Ly PP 700ml In 2 Màu',
            'slug'      => 'ly-pp-700ml-' . uniqid(),
            'sku'       => 'LY-700-' . strtoupper(uniqid()),
            'price'     => 2500,
            'unit'      => 'ly',
            'stock_qty' => 50000,
            'status'    => ProductStatus::Active->value,
        ]);

        $orderRes = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/order/orders', [
            'customer_id'          => $customer->id,
            'order_type'           => OrderType::Consignment->value,
            'status'               => OrderStatus::Completed->value,
            'payment_method'       => 'bank_transfer',
            'payment_status'       => 'unpaid',
            'paid_amount'          => 0,
            'shipping_method'      => ShippingMethod::Express->value,
            'driver_name'          => 'Anh Tài AI Test',
            'driver_phone'         => '0909555111',
            'driver_vehicle_plate' => '51C-777.88',
            'items'                => [
                [
                    'product_id' => $product->id,
                    'quantity'   => 1000,
                    'unit_price' => 2500,
                ],
            ],
        ])->assertCreated();

        $orderId = (int) $orderRes->json('data.id');
        $orderCode = (string) $orderRes->json('data.order_code');
        /** @var CustomerStock $stock */
        $stock = CustomerStock::query()->where('order_id', $orderId)->firstOrFail();

        $shipRes = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/shipping/shipments', [
            'shipment_type'   => ShipmentType::ConsignmentDispatch->value,
            'customer_id'     => $customer->id,
            'shipping_method' => ShippingMethod::Express->value,
            'carrier_name'    => 'GHN',
            'tracking_code'   => 'GHN-STAGE4',
            'shipping_fee'    => 45000,
            'status'          => ShipmentStatus::Dispatched->value,
            'items'           => [
                ['customer_stock_id' => $stock->id, 'quantity' => 400],
            ],
        ])->assertCreated();

        $shipmentId = (int) $shipRes->json('data.id');
        $shipmentCode = (string) $shipRes->json('data.shipment_code');

        // Đợt thu 1: Cọc chuyển khoản 1.000.000 đã xác nhận
        $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $orderId,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::BankTransfer->value,
            'amount'           => 1000000,
            'status'           => PaymentStatus::Confirmed->value,
            'reference_code'   => 'VCB-1000K',
        ])->assertCreated();

        // Đợt thu 2: Thu hộ COD 500.000 gắn với Shipment #1 (chờ đối soát)
        $pay2Res = $this->actingAs($user, 'sanctum')->postJson('/api/v1/admin/payment/payments', [
            'order_id'         => $orderId,
            'shipment_id'      => $shipmentId,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::Cod->value,
            'amount'           => 500000,
            'status'           => PaymentStatus::Pending->value,
        ])->assertCreated();

        return [
            'customer'      => $customer,
            'order_id'      => $orderId,
            'order_code'    => $orderCode,
            'stock'         => $stock->fresh(),
            'shipment_id'   => $shipmentId,
            'shipment_code' => $shipmentCode,
            'payment2_code' => (string) $pay2Res->json('data.payment_code'),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra 3 QueryableEntity, 3 ReportMetricProvider và 2 Preset đồng bộ đủ entity.
     * =====================================================================
     */
    public function test_registries_and_presets_include_customer_stock_shipping_and_payment(): void
    {
        /** @var QueryableEntityRegistryContract $entityRegistry */
        $entityRegistry = app(QueryableEntityRegistryContract::class);
        $this->assertTrue($entityRegistry->has('customer_stock'));
        $this->assertTrue($entityRegistry->has('shipping'));
        $this->assertTrue($entityRegistry->has('payment'));

        /** @var ReportMetricRegistryContract $metricRegistry */
        $metricRegistry = app(ReportMetricRegistryContract::class);
        $this->assertNotNull($metricRegistry->get('customer_stock'));
        $this->assertNotNull($metricRegistry->get('shipping'));
        $this->assertNotNull($metricRegistry->get('payment'));

        app(AgentSkillSyncService::class)->syncAll();
        app(AgentPresetSyncService::class)->syncAll();

        $centralAgent = AiAgent::query()->where('code', CentralAssistantPreset::CODE)->firstOrFail();
        $salesAgent = AiAgent::query()->where('code', SalesConsultantPreset::CODE)->firstOrFail();

        foreach (['customer_stock', 'shipping', 'payment'] as $entityKey) {
            $this->assertContains($entityKey, $centralAgent->allowedQueryEntities());
            $this->assertContains($entityKey, $salesAgent->allowedQueryEntities());
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `studio.query_data` và `studio.executive_summary`
     * truy vấn chính xác 3 module mới kèm bảo vệ quyền & allowlist.
     * =====================================================================
     */
    public function test_query_system_data_and_executive_summary_work_across_three_new_modules(): void
    {
        $owner = $this->makeUser([
            'order.view',
            'order.create',
            'order.update',
            'order.manage',
            'customer_stock.view',
            'shipping.view',
            'shipping.create',
            'payment.view',
            'payment.create',
        ]);

        $scenario = $this->seedFullCommerceScenario($owner);

        $fullContext = new AgentExecutionContext(
            userId: $owner->id,
            variables: [
                'allowed_query_entities' => [
                    'order',
                    'order_management',
                    'customer_stock',
                    'shipping',
                    'payment',
                ],
            ],
        );

        /** @var QuerySystemDataTool $queryTool */
        $queryTool = app(QuerySystemDataTool::class);

        // 1. Tra cứu tồn kho ký gửi qua SĐT khách hàng + nạp lịch sử movements
        $stockJson = json_decode($queryTool->execute([
            'entity'       => 'customer_stock',
            'filters_json' => json_encode(['customer_phone' => '0912345678', 'only_available' => true]),
            'includes'     => ['movements', 'order'],
        ], $fullContext), true);

        $this->assertTrue($stockJson['ok']);
        $this->assertSame(1, $stockJson['count']);
        $this->assertSame(600, $stockJson['items'][0]['remaining_qty']);
        $this->assertSame(400, $stockJson['items'][0]['delivered_qty']);
        $this->assertSame($scenario['order_code'], $stockJson['items'][0]['order_code']);
        $this->assertNotEmpty($stockJson['items'][0]['movements']);

        // 2. Tra cứu đợt giao hàng qua mã vận đơn + nạp danh sách items
        $shipJson = json_decode($queryTool->execute([
            'entity'       => 'shipping',
            'filters_json' => json_encode(['tracking_code' => 'GHN-STAGE4']),
            'includes'     => ['items'],
        ], $fullContext), true);

        $this->assertTrue($shipJson['ok']);
        $this->assertSame(1, $shipJson['count']);
        $this->assertSame($scenario['shipment_code'], $shipJson['items'][0]['shipment_code']);
        $this->assertSame('Anh Tài AI Test', $shipJson['items'][0]['driver_name']);
        $this->assertSame('0909555111', $shipJson['items'][0]['driver_phone']);
        $this->assertSame('51C-777.88', $shipJson['items'][0]['driver_vehicle_plate']);
        $this->assertSame(400, $shipJson['items'][0]['total_quantity']);
        $this->assertEquals(45000.0, $shipJson['items'][0]['shipping_fee']);
        $this->assertCount(1, $shipJson['items'][0]['items']);

        // 2b. Tra cứu order_management theo driver_keyword đọc được tài xế đang chạy đơn
        $orderMgmtJson = json_decode($queryTool->execute([
            'entity'       => 'order_management',
            'filters_json' => json_encode(['driver_keyword' => 'Anh Tài AI Test']),
        ], $fullContext), true);

        $this->assertTrue($orderMgmtJson['ok']);
        $this->assertSame(1, $orderMgmtJson['count']);
        $this->assertSame($scenario['order_code'], $orderMgmtJson['items'][0]['order_code']);
        $this->assertSame('0909555111', $orderMgmtJson['items'][0]['driver_phone']);
        $this->assertSame('51C-777.88', $orderMgmtJson['items'][0]['driver_vehicle_plate']);

        // 3. Tra cứu lịch sử thanh toán qua mã đơn hàng + nạp tổng hợp công nợ đơn
        $payJson = json_decode($queryTool->execute([
            'entity'       => 'payment',
            'filters_json' => json_encode(['order_code' => $scenario['order_code']]),
            'includes'     => ['order'],
        ], $fullContext), true);

        $this->assertTrue($payJson['ok']);
        $this->assertSame(2, $payJson['count']);
        $codRow = collect($payJson['items'])->firstWhere('payment_code', $scenario['payment2_code']);
        $this->assertNotNull($codRow);
        $this->assertSame($scenario['shipment_code'], $codRow['shipment_code']);
        $this->assertEquals(1000000.0, $codRow['order']['paid_amount']);
        $this->assertEquals(1500000.0, $codRow['order']['remaining_amount']);

        // 4. Báo cáo điều hành ExecutiveSummaryTool trên 3 domain mới
        /** @var ExecutiveSummaryTool $summaryTool */
        $summaryTool = app(ExecutiveSummaryTool::class);
        $summaryJson = json_decode($summaryTool->execute([
            'domains' => ['customer_stock', 'shipping', 'payment'],
        ], $fullContext), true);

        $this->assertTrue($summaryJson['ok']);
        $this->assertSame(600, $summaryJson['sections']['customer_stock']['metrics']['stock_snapshot']['total_remaining_qty']);
        $this->assertEquals(45000.0, $summaryJson['sections']['shipping']['metrics']['shipments_summary']['total_shipping_fee']);
        $this->assertEquals(1000000.0, $summaryJson['sections']['payment']['metrics']['cashflow_summary']['net_collected']);
        $this->assertEquals(500000.0, $summaryJson['sections']['payment']['metrics']['pending_snapshot']['pending_amount']);

        // 5. Bảo mật: chặn khi thiếu quyền `payment.view` hoặc không nằm trong `allowed_query_entities`
        $noPayUser = $this->makeUser(['customer_stock.view']);
        $restrictedCtx = new AgentExecutionContext(
            userId: $noPayUser->id,
            variables: ['allowed_query_entities' => ['customer_stock', 'payment']],
        );

        $deniedQuery = json_decode($queryTool->execute(['entity' => 'payment'], $restrictedCtx), true);
        $this->assertFalse($deniedQuery['ok']);

        $deniedDisallowed = json_decode($queryTool->execute(['entity' => 'shipping'], $restrictedCtx), true);
        $this->assertFalse($deniedDisallowed['ok']);

        $deniedSummary = json_decode($summaryTool->execute([
            'domains' => ['customer_stock', 'payment'],
        ], $restrictedCtx), true);
        $this->assertTrue($deniedSummary['sections']['customer_stock']['ok']);
        $this->assertFalse($deniedSummary['sections']['payment']['ok']);
    }
}
