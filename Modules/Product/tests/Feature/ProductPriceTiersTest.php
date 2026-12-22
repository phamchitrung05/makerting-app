<?php

namespace Modules\Product\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Identity\Models\User;
use Modules\Order\Services\OrderItemSnapshotResolver;
use Modules\Order\Services\OrderLookupService;
use Modules\Product\Ai\Entities\ProductQueryEntity;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductPriceTier;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test bảng giá theo số lượng (`product_price_tiers`)
 * cho cả sản phẩm có biến thể SKU lẫn sản phẩm đơn lẻ, đồng bộ sang Order
 * lookup/snapshot (ưu tiên bậc giá nhưng vẫn cho sửa tay) và AI Query Entity.
 * =====================================================================
 */
class ProductPriceTiersTest extends TestCase
{
    use RefreshDatabase;

    private function adminUser(): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $perms = ['product.view', 'product.create', 'product.update', 'product.manage'];
        foreach ($perms as $perm) {
            Permission::findOrCreate($perm, 'admin');
        }

        $user = User::query()->create([
            'name'     => 'Price Tier Admin',
            'email'    => 'price-tier-admin@example.test',
            'password' => Hash::make('secret123'),
        ]);
        $user->givePermissionTo($perms);

        return $user;
    }

    public function test_create_and_update_product_with_variant_price_tiers_allows_same_min_qty_across_different_skus(): void
    {
        Sanctum::actingAs($this->adminUser());

        $payload = [
            'name'         => 'Ly giấy 2 lớp',
            'price'        => 1000,
            'unit'         => 'cái',
            'status'       => 'active',
            'has_variants' => true,
            'variants'     => [
                [
                    'name'        => 'Size 12oz',
                    'sku'         => 'LG-12OZ',
                    'price'       => 1200,
                    'stock_qty'   => 500,
                    'is_default'  => true,
                    'price_tiers' => [
                        ['min_qty' => 300, 'price' => 850, 'note' => 'Sỉ lớn'],
                        ['min_qty' => 100, 'price' => 1000, 'note' => 'Sỉ nhỏ'],
                    ],
                ],
                [
                    'name'        => 'Size 16oz',
                    'sku'         => 'LG-16OZ',
                    'price'       => 1500,
                    'stock_qty'   => 500,
                    'is_default'  => false,
                    'price_tiers' => [
                        ['min_qty' => 100, 'price' => 1300],
                    ],
                ],
            ],
        ];

        $createRes = $this->postJson('/api/v1/admin/product/products', $payload)->assertCreated();
        $productId = (int) $createRes->json('data.id');
        $variants = $createRes->json('data.variants');

        $this->assertCount(2, $variants);
        // Sắp xếp tự động tăng dần theo min_qty
        $this->assertSame(100, $variants[0]['price_tiers'][0]['min_qty']);
        $this->assertSame(1000.0, (float) $variants[0]['price_tiers'][0]['price']);
        $this->assertSame(300, $variants[0]['price_tiers'][1]['min_qty']);
        $this->assertSame(850.0, (float) $variants[0]['price_tiers'][1]['price']);
        $this->assertSame(100, $variants[1]['price_tiers'][0]['min_qty']);
        $this->assertSame(1300.0, (float) $variants[1]['price_tiers'][0]['price']);

        // Chặn trùng min_qty trong CÙNG 1 SKU
        $dupPayload = $payload;
        $dupPayload['variants'][0]['sku'] = 'LG-12OZ-DUP';
        $dupPayload['variants'][1]['sku'] = 'LG-16OZ-DUP';
        $dupPayload['variants'][0]['price_tiers'] = [
            ['min_qty' => 100, 'price' => 1000],
            ['min_qty' => 100, 'price' => 950],
        ];

        $this->postJson('/api/v1/admin/product/products', $dupPayload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['variants.0.price_tiers.1.min_qty']);

        // Kiểm tra OrderLookupService trả kèm price_tiers trên từng sku_option
        $lookup = app(OrderLookupService::class)->lookupProducts(ids: [$productId]);
        $this->assertCount(1, $lookup);
        $this->assertCount(2, $lookup[0]['sku_options'][0]['price_tiers']);

        // Kiểm tra OrderItemSnapshotResolver: không truyền unit_price -> tự áp mốc giá; có truyền -> giữ giá sửa tay
        $variant12ozId = (int) $variants[0]['id'];
        $resolver = app(OrderItemSnapshotResolver::class);

        $resolved = $resolver->resolveAll([
            ['product_id' => $productId, 'product_variant_id' => $variant12ozId, 'quantity' => 50],
            ['product_id' => $productId, 'product_variant_id' => $variant12ozId, 'quantity' => 150],
            ['product_id' => $productId, 'product_variant_id' => $variant12ozId, 'quantity' => 350],
            ['product_id' => $productId, 'product_variant_id' => $variant12ozId, 'quantity' => 350, 'unit_price' => 777],
        ]);

        $this->assertSame(1200.0, (float) $resolved[0]['unit_price']);
        $this->assertSame(1000.0, (float) $resolved[1]['unit_price']);
        $this->assertSame(850.0, (float) $resolved[2]['unit_price']);
        $this->assertSame(777.0, (float) $resolved[3]['unit_price']);

        // Kiểm tra AI ProductQueryEntity trả kèm price_tiers trong variants
        $entityRows = (new ProductQueryEntity())->executeQuery(new QueryEntityRequestDto(
            entity: 'product',
            fields: ['id', 'name', 'price', 'price_tiers'],
            includes: ['variants'],
            id: (string) $productId,
            limit: 5,
        ));
        $this->assertCount(1, $entityRows);
        $this->assertCount(2, $entityRows[0]['variants'][0]['price_tiers']);
    }

    public function test_simple_product_price_tiers_sync_and_helper_resolution(): void
    {
        Sanctum::actingAs($this->adminUser());

        $createRes = $this->postJson('/api/v1/admin/product/products', [
            'name'         => 'Túi zip kraft',
            'sku'          => 'TZ-KRAFT',
            'price'        => 2500,
            'unit'         => 'cái',
            'status'       => 'active',
            'has_variants' => false,
            'price_tiers'  => [
                ['min_qty' => 200, 'price' => 2000],
                ['min_qty' => 100, 'price' => 2200],
            ],
        ])->assertCreated();

        $productId = (int) $createRes->json('data.id');
        $tiers = $createRes->json('data.price_tiers');
        $this->assertCount(2, $tiers);
        $this->assertSame(100, $tiers[0]['min_qty']);
        $this->assertSame(200, $tiers[1]['min_qty']);

        $product = Product::query()->with('priceTiers')->findOrFail($productId);
        $this->assertSame(2500.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 50, 2500));
        $this->assertSame(2200.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 100, 2500));
        $this->assertSame(2000.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 500, 2500));

        // Cập nhật xóa sạch các mốc giá
        $this->putJson("/api/v1/admin/product/products/{$productId}", [
            'price_tiers' => [],
        ])->assertOk()->assertJsonCount(0, 'data.price_tiers');
    }
}
