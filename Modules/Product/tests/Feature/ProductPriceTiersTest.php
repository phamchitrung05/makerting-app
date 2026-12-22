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
                    'price'         => 1200,
                    'min_order_qty' => 10,
                    'stock_qty'     => 500,
                    'is_default'    => true,
                    'price_tiers'   => [
                        ['min_qty' => 300, 'max_qty' => null, 'price' => 850, 'note' => 'Sỉ lớn'],
                        ['min_qty' => 100, 'max_qty' => 299, 'price' => 1000, 'note' => 'Sỉ nhỏ'],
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
        // MOQ của SKU tự đồng bộ theo mốc số lượng nhỏ nhất khi có price_tiers
        $this->assertSame(100, $variants[0]['min_order_qty']);
        $this->assertSame(100, $variants[1]['min_order_qty']);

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
            'name'          => 'Túi zip kraft',
            'sku'           => 'TZ-KRAFT',
            'price'         => 2500,
            'min_order_qty' => 5,
            'unit'          => 'cái',
            'status'        => 'active',
            'has_variants'  => false,
            'price_tiers'   => [
                ['min_qty' => 200, 'max_qty' => null, 'price' => 2000],
                ['min_qty' => 100, 'max_qty' => 199, 'price' => 2200],
            ],
        ])->assertCreated();

        $productId = (int) $createRes->json('data.id');
        $tiers = $createRes->json('data.price_tiers');
        $this->assertCount(2, $tiers);
        $this->assertSame(100, $tiers[0]['min_qty']);
        $this->assertSame(200, $tiers[1]['min_qty']);
        // MOQ của SP đơn lẻ tự đồng bộ theo mốc số lượng nhỏ nhất
        $this->assertSame(100, (int) $createRes->json('data.min_order_qty'));

        $product = Product::query()->with('priceTiers')->findOrFail($productId);
        $this->assertSame(2500.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 50, 2500));
        $this->assertSame(2200.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 100, 2500));
        $this->assertSame(2000.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 500, 2500));

        // Cập nhật xóa sạch các mốc giá
        $this->putJson("/api/v1/admin/product/products/{$productId}", [
            'price_tiers' => [],
        ])->assertOk()->assertJsonCount(0, 'data.price_tiers');
    }

    public function test_price_tier_ranges_validation_and_resolution(): void
    {
        Sanctum::actingAs($this->adminUser());

        // Chặn max_qty < min_qty
        $this->postJson('/api/v1/admin/product/products', [
            'name'         => 'Hộp giấy invalid',
            'sku'          => 'HG-INV-1',
            'price'        => 5000,
            'unit'         => 'cái',
            'status'       => 'active',
            'has_variants' => false,
            'price_tiers'  => [
                ['min_qty' => 20, 'max_qty' => 10, 'price' => 4500],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['price_tiers.0.max_qty']);

        // Chặn chồng khoảng giữa 2 khoảng đóng [10-30] và [20-50]
        $this->postJson('/api/v1/admin/product/products', [
            'name'         => 'Hộp giấy overlap',
            'sku'          => 'HG-OVL-1',
            'price'        => 5000,
            'unit'         => 'cái',
            'status'       => 'active',
            'has_variants' => false,
            'price_tiers'  => [
                ['min_qty' => 10, 'max_qty' => 30, 'price' => 4500],
                ['min_qty' => 20, 'max_qty' => 50, 'price' => 4000],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['price_tiers.1.min_qty']);

        // Chặn chồng khoảng khi có khoảng mở [100, +∞) và [150-200]
        $this->postJson('/api/v1/admin/product/products', [
            'name'         => 'Hộp giấy overlap open',
            'sku'          => 'HG-OVL-2',
            'price'        => 5000,
            'unit'         => 'cái',
            'status'       => 'active',
            'has_variants' => false,
            'price_tiers'  => [
                ['min_qty' => 100, 'max_qty' => null, 'price' => 3500],
                ['min_qty' => 150, 'max_qty' => 200, 'price' => 3000],
            ],
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['price_tiers.1.min_qty']);

        // Tạo hợp lệ với khoảng [10-20], [50-100], [101-null]
        $createRes = $this->postJson('/api/v1/admin/product/products', [
            'name'         => 'Hộp giấy range',
            'sku'          => 'HG-RANGE',
            'price'        => 5000,
            'unit'         => 'cái',
            'status'       => 'active',
            'has_variants' => false,
            'price_tiers'  => [
                ['min_qty' => 50, 'max_qty' => 100, 'price' => 4000],
                ['min_qty' => 10, 'max_qty' => 20, 'price' => 4500],
                ['min_qty' => 101, 'max_qty' => null, 'price' => 3500],
            ],
        ])->assertCreated();

        $productId = (int) $createRes->json('data.id');
        $tiers = $createRes->json('data.price_tiers');
        $this->assertSame(10, $tiers[0]['min_qty']);
        $this->assertSame(20, $tiers[0]['max_qty']);
        $this->assertSame(50, $tiers[1]['min_qty']);
        $this->assertSame(100, $tiers[1]['max_qty']);
        $this->assertSame(101, $tiers[2]['min_qty']);
        $this->assertNull($tiers[2]['max_qty']);
        $this->assertSame(10, (int) $createRes->json('data.min_order_qty'));

        $product = Product::query()->with('priceTiers')->findOrFail($productId);
        // Trong [10-20]
        $this->assertSame(4500.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 10, 5000));
        $this->assertSame(4500.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 20, 5000));
        // Lọt khe [21-49] -> fallback giá bán mặc định
        $this->assertSame(5000.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 30, 5000));
        // Trong [50-100]
        $this->assertSame(4000.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 50, 5000));
        $this->assertSame(4000.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 100, 5000));
        // Trên mức mở [101, +∞)
        $this->assertSame(3500.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 101, 5000));
        $this->assertSame(3500.0, ProductPriceTier::resolvePriceForQuantity($product->priceTiers, 500, 5000));
    }
}
