<?php

namespace Modules\Inventory\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\User;
use Modules\Inventory\Enums\InventoryMovementType;
use Modules\Inventory\Models\InventoryItem;
use Modules\Inventory\Models\InventoryMovement;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductVariant;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test API nhập kho hàng loạt (`items/bulk-import`).
 * =====================================================================
 */
class InventoryBulkImportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['product.view', 'product.create', 'inventory.view', 'inventory.manage'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    /**
     * @param  list<string>  $permissions
     */
    private function makeAdmin(array $permissions): User
    {
        $user = User::query()->create([
            'name'      => 'Bulk Inventory Tester',
            'email'     => 'bulk-inv-' . uniqid() . '@example.test',
            'password'  => Hash::make('secret123'),
            'is_active' => true,
        ]);
        $user->givePermissionTo($permissions);

        return $user;
    }

    public function test_bulk_import_updates_multiple_skus_records_movements_and_syncs_catalog(): void
    {
        $admin = $this->makeAdmin(['product.view', 'product.create', 'inventory.view', 'inventory.manage']);

        $productA = Product::query()->create([
            'name'      => 'Ly nhựa PP',
            'sku'       => 'LY-PP-BASE',
            'price'     => 1000,
            'unit'      => 'cái',
            'stock_qty' => 50,
            'status'    => ProductStatus::Active->value,
        ]);
        $variantA1 = ProductVariant::query()->create([
            'product_id' => $productA->id,
            'name'       => 'Size 500ml',
            'sku'        => 'LY-PP-500',
            'price'      => 1000,
            'unit'       => 'cái',
            'stock_qty'  => 50,
            'is_default' => true,
        ]);
        $productB = Product::query()->create([
            'name'      => 'Nắp cầu phi 95',
            'sku'       => 'NAP-95',
            'price'     => 300,
            'unit'      => 'cái',
            'stock_qty' => 20,
            'status'    => ProductStatus::Active->value,
        ]);

        $itemA = InventoryItem::query()->create([
            'item_key'           => "v:{$variantA1->id}",
            'product_id'         => $productA->id,
            'product_variant_id' => $variantA1->id,
            'sku'                => 'LY-PP-500',
            'product_name'       => $productA->name,
            'variant_name'       => $variantA1->name,
            'unit'               => 'cái',
            'on_hand_qty'        => 50,
            'reserved_qty'       => 10,
            'available_qty'      => 40,
        ]);

        $itemB = InventoryItem::query()->create([
            'item_key'           => "p:{$productB->id}",
            'product_id'         => $productB->id,
            'product_variant_id' => null,
            'sku'                => 'NAP-95',
            'product_name'       => $productB->name,
            'variant_name'       => null,
            'unit'               => 'cái',
            'on_hand_qty'        => 20,
            'reserved_qty'       => 0,
            'available_qty'      => 20,
        ]);

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/inventory/items/bulk-import', [
                'items' => [
                    ['inventory_item_id' => $itemA->id, 'quantity' => 1000],
                    ['inventory_item_id' => $itemB->id, 'quantity' => 500],
                ],
                'note'  => 'Lô hàng về 22/12',
            ])
            ->assertOk()
            ->assertJsonPath('data.imported_count', 2)
            ->assertJsonPath('data.total_quantity', 1500);

        $this->assertCount(2, $res->json('data.items'));

        $itemA->refresh();
        $itemB->refresh();
        $this->assertSame(1050, $itemA->on_hand_qty);
        $this->assertSame(10, $itemA->reserved_qty);
        $this->assertSame(1040, $itemA->available_qty);
        $this->assertSame(520, $itemB->on_hand_qty);
        $this->assertSame(520, $itemB->available_qty);

        // Đồng bộ ngược sang Product / ProductVariant
        $this->assertSame(1040, (int) $variantA1->fresh()->stock_qty);
        $this->assertSame(520, (int) $productB->fresh()->stock_qty);

        // Kiểm tra sổ cái biến động
        $movements = InventoryMovement::query()
            ->where('reference_type', 'manual_bulk_import')
            ->orderBy('inventory_item_id')
            ->get();

        $this->assertCount(2, $movements);
        $this->assertSame(InventoryMovementType::StockIn->value, $movements[0]->type);
        $this->assertSame(1000, $movements[0]->qty_delta);
        $this->assertSame('Lô hàng về 22/12', $movements[0]->note);
        $this->assertSame(500, $movements[1]->qty_delta);
        $this->assertSame('Lô hàng về 22/12', $movements[1]->note);
    }

    public function test_bulk_import_validation_and_permissions(): void
    {
        $viewer = $this->makeAdmin(['inventory.view']);
        $manager = $this->makeAdmin(['inventory.view', 'inventory.manage']);

        $product = Product::query()->create([
            'name'      => 'Túi chữ T',
            'sku'       => 'TUI-T',
            'price'     => 500,
            'unit'      => 'cái',
            'stock_qty' => 10,
            'status'    => ProductStatus::Active->value,
        ]);
        $item = InventoryItem::query()->create([
            'item_key'      => "p:{$product->id}",
            'product_id'    => $product->id,
            'sku'           => 'TUI-T',
            'product_name'  => $product->name,
            'unit'          => 'cái',
            'on_hand_qty'   => 10,
            'reserved_qty'  => 0,
            'available_qty' => 10,
        ]);

        // Chỉ có quyền xem -> bị chặn 403
        $this->actingAs($viewer, 'sanctum')
            ->postJson('/api/v1/admin/inventory/items/bulk-import', [
                'items' => [['inventory_item_id' => $item->id, 'quantity' => 100]],
            ])
            ->assertForbidden();

        // Chặn trùng SKU trong cùng đợt
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/inventory/items/bulk-import', [
                'items' => [
                    ['inventory_item_id' => $item->id, 'quantity' => 100],
                    ['inventory_item_id' => $item->id, 'quantity' => 200],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.inventory_item_id', 'items.1.inventory_item_id']);

        // Chặn số lượng <= 0
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/inventory/items/bulk-import', [
                'items' => [
                    ['inventory_item_id' => $item->id, 'quantity' => 0],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.quantity']);

        // Chặn danh sách rỗng
        $this->actingAs($manager, 'sanctum')
            ->postJson('/api/v1/admin/inventory/items/bulk-import', [
                'items' => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items']);

        // Đảm bảo không bị cập nhật dở dang
        $this->assertSame(10, $item->fresh()->on_hand_qty);
    }
}
