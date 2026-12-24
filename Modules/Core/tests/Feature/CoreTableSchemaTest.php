<?php

namespace Modules\Core\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\Identity\Models\User;
use Modules\Inventory\Models\InventoryItem;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductServiceItem;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;
use Modules\Taxonomy\Models\Category;
use Modules\Taxonomy\Models\Tag;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test xác minh Registry TableSchema & API lọc cho tất cả module.
 * =====================================================================
 */
class CoreTableSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const REQUIRED_PERMS = [
        'order.view',
        'product.view',
        'customer.view',
        'inventory.view',
        'customer_stock.view',
        'shipping.view',
        'payment.view',
        'taxonomy.view',
        'workflow.view',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::REQUIRED_PERMS as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    private function admin(array $perms = self::REQUIRED_PERMS): User
    {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Table Admin {$seq}",
            'email'    => "table-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    public function test_all_module_table_schemas_are_registered_and_permission_gated(): void
    {
        $scopes = [
            'order',
            'product',
            'product_service',
            'customer',
            'inventory',
            'customer_stock',
            'shipping',
            'payment',
            'taxonomy_category',
            'taxonomy_tag',
            'ai_workflow',
        ];

        $authorized = $this->admin();
        $unauthorized = $this->admin([]);

        foreach ($scopes as $scope) {
            $this->actingAs($authorized, 'sanctum')
                ->getJson("/api/v1/admin/core/tables/{$scope}")
                ->assertOk()
                ->assertJsonPath('data.scope', $scope)
                ->assertJsonStructure([
                    'data' => [
                        'scope',
                        'filters' => [
                            '*' => ['key', 'label', 'type'],
                        ],
                        'columns' => [
                            '*' => ['key', 'title', 'default_visible', 'locked'],
                        ],
                    ],
                ]);

            $this->actingAs($unauthorized, 'sanctum')
                ->getJson("/api/v1/admin/core/tables/{$scope}")
                ->assertForbidden();
        }
    }

    public function test_newly_integrated_list_endpoints_support_dynamic_filters(): void
    {
        $admin = $this->admin();

        // 1. ProductService: is_active + category_id + created_from/created_to
        $catA = Category::query()->create(['name' => 'In ly test', 'scope' => 'product', 'status' => 'active']);
        $svcRecent = ProductServiceItem::query()->create([
            'name' => 'In lụa 1 màu', 'price' => 500, 'is_active' => true, 'sort_order' => 1,
        ]);
        $svcRecent->categories()->attach($catA->id);

        $svcOld = ProductServiceItem::query()->create([
            'name' => 'Cán màng cũ', 'price' => 800, 'is_active' => false, 'sort_order' => 2,
        ]);
        $svcOld->forceFill(['created_at' => Carbon::parse('2025-01-10 08:00:00')])->save();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/product/services?is_active=1&category_id=' . $catA->id . '&created_from=' . now()->toDateString())
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $svcRecent->id);

        // 2. Customer: is_active + created_from/created_to
        $custNew = Customer::query()->create(['name' => 'Khách Mới', 'phone' => '0901111111', 'is_active' => true]);
        $custOld = Customer::query()->create(['name' => 'Khách Cũ', 'phone' => '0902222222', 'is_active' => true]);
        $custOld->forceFill(['created_at' => Carbon::parse('2025-02-01 10:00:00')])->save();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/customer/customers?is_active=1&created_to=2025-12-31')
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $custOld->id);

        // 3. Inventory: category_id + updated_from/updated_to
        $prodCat = Product::query()->create([
            'name' => 'Ly Nhựa PP', 'slug' => 'ly-nhua-pp', 'price' => 1000, 'status' => ProductStatus::Active,
        ]);
        $prodCat->categories()->attach($catA->id);

        InventoryItem::query()->create([
            'item_key'            => $prodCat->id . '::PP-360',
            'product_id'          => $prodCat->id,
            'product_name'        => $prodCat->name,
            'sku'                 => 'PP-360',
            'on_hand_qty'         => 100,
            'reserved_qty'        => 0,
            'available_qty'       => 100,
            'low_stock_threshold' => 10,
        ]);

        $prodOther = Product::query()->create([
            'name' => 'Túi Kraft', 'slug' => 'tui-kraft', 'price' => 2000, 'status' => ProductStatus::Active,
        ]);
        InventoryItem::query()->create([
            'item_key'            => $prodOther->id . '::KRAFT-1',
            'product_id'          => $prodOther->id,
            'product_name'        => $prodOther->name,
            'sku'                 => 'KRAFT-1',
            'on_hand_qty'         => 50,
            'reserved_qty'        => 0,
            'available_qty'       => 50,
            'low_stock_threshold' => 10,
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/inventory/products?category_id=' . $catA->id . '&updated_from=' . now()->toDateString())
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.product_id', $prodCat->id);

        // 4. CustomerStock: stocked_from + customer_id
        $order = Order::query()->create([
            'order_code'     => 'ORD-TEST-001',
            'customer_id'    => $custNew->id,
            'status'         => OrderStatus::Completed->value,
            'payment_status' => OrderPaymentStatus::Unpaid->value,
            'subtotal'       => 100000,
            'total_amount'   => 100000,
        ]);
        $orderItem = OrderItem::query()->create([
            'order_id'     => $order->id,
            'product_id'   => $prodCat->id,
            'product_name' => 'Ly Nhựa PP',
            'quantity'     => 500,
            'unit_price'   => 200,
            'line_total'   => 100000,
        ]);
        CustomerStock::query()->create([
            'stock_code'    => 'STK-TEST-001',
            'order_id'      => $order->id,
            'order_item_id' => $orderItem->id,
            'customer_id'   => $custNew->id,
            'product_id'    => $prodCat->id,
            'product_name'  => 'Ly Nhựa PP',
            'initial_qty'   => 500,
            'delivered_qty' => 0,
            'remaining_qty' => 500,
            'status'        => CustomerStockStatus::InStock->value,
            'stocked_at'    => '2026-06-15 10:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/customer-stock/stocks?group_by=order&customer_id=' . $custNew->id . '&stocked_from=2026-06-01&stocked_to=2026-06-30')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/customer-stock/stocks?group_by=order&stocked_from=2026-07-01')
            ->assertOk()
            ->assertJsonCount(0, 'data.items');

        // 5. Shipping: created_from/created_to
        $shipment = Shipment::query()->create([
            'shipment_code'   => 'SHIP-TEST-001',
            'customer_id'     => $custNew->id,
            'order_id'        => $order->id,
            'shipment_type'   => ShipmentType::DirectOrder->value,
            'shipping_method' => ShippingMethod::Pickup->value,
            'status'          => ShipmentStatus::Pending->value,
            'shipping_fee'    => 0,
        ]);
        $shipment->forceFill(['created_at' => Carbon::parse('2026-05-10 09:00:00')])->save();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/shipping/shipments?created_from=2026-05-01&created_to=2026-05-31')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        // 6. Payment: paid_from/paid_to
        Payment::query()->create([
            'payment_code'     => 'PAY-TEST-001',
            'order_id'         => $order->id,
            'customer_id'      => $custNew->id,
            'transaction_type' => PaymentTransactionType::Payment->value,
            'method'           => PaymentMethod::Cash->value,
            'status'           => PaymentStatus::Confirmed->value,
            'amount'           => 100000,
            'paid_at'          => '2026-05-12 14:00:00',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/payment/payments?paid_from=2026-05-10&paid_to=2026-05-20')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        // 7. Taxonomy Category & Tag: scope + status + created_from
        Tag::query()->create(['name' => 'Tag VIP', 'scope' => 'product', 'status' => 'active']);
        Tag::query()->create(['name' => 'Tag Off', 'scope' => 'blog', 'status' => 'inactive']);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/taxonomy/categories?scope=product&status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/taxonomy/tags?scope=product&status=active')
            ->assertOk()
            ->assertJsonCount(1, 'data.items');
    }
}
