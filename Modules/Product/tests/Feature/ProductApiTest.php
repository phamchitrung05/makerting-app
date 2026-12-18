<?php

namespace Modules\Product\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Registries\SlugRegistry;
use Modules\Identity\Models\User;
use Modules\Identity\Registries\PermissionRegistry;
use Modules\Media\Actions\UploadMediaAssetAction;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Registries\MediaSlotRegistry;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductServiceItem;
use Modules\Taxonomy\Models\Category;
use Modules\Seo\Contracts\SeoMetadataServiceContract;
use Modules\Seo\Contracts\SeoModelRegistryContract;
use Modules\Seo\Registries\SeoModelRegistry;
use Modules\Taxonomy\Registries\TaxonomyRegistry;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Feature test toàn diện cho module Product.
 * =====================================================================
 *
 * Kiểm chứng:
 * - Schema bảng `products` và việc đăng ký vào các Registry nền tảng
 *   (`PermissionRegistry`, `SlugRegistry`, `TaxonomyRegistry`, `MediaSlotRegistry`,
 *   `SeoModelRegistry`, `AgentToolRegistryContract`).
 * - Full CRUD API `/api/v1/admin/product/products` & `/products/options` kèm
 *   filter, KPI `status_counts`, `HasSlug`, `HasTaxonomy`, `HasThumbnail`,
 *   `HasGallery`, `HasSeoMeta` và phân quyền Spatie `product.*`.
 * - 2 AI Tools `product.search` & `product.get_detail` đọc thông tin tư vấn.
 * =====================================================================
 */
class ProductApiTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpIsolatedMediaDisks();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([
            'product.view',
            'product.create',
            'product.update',
            'product.manage',
        ] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'admin']);
        }
    }

    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    private function admin(array $perms = [
        'product.view',
        'product.create',
        'product.update',
        'product.manage',
    ]): User {
        static $seq = 0;
        $seq++;

        $user = User::query()->create([
            'name'     => "Product Admin {$seq}",
            'email'    => "product-admin-{$seq}@example.test",
            'password' => Hash::make('secret123'),
        ]);

        if ($perms !== []) {
            $user->givePermissionTo($perms);
        }

        return $user;
    }

    private function makePngMedia(User $owner, string $name = 'product.png', int $r = 30): MediaAsset
    {
        $img = imagecreatetruecolor(12, 12);
        imagefill($img, 0, 0, imagecolorallocate($img, $r, 120, 200));
        $tmp = tempnam(sys_get_temp_dir(), 'prd_img_') . '.png';
        imagepng($img, $tmp);
        imagedestroy($img);

        $file = new UploadedFile($tmp, $name, 'image/png', null, true);

        return app(UploadMediaAssetAction::class)->execute($file, [
            'folder'     => 'products',
            'visibility' => MediaAsset::VISIBILITY_PUBLIC,
            'created_by' => $owner->id,
        ]);
    }

    public function test_products_schema_and_registries_are_properly_configured(): void
    {
        $this->assertTrue(Schema::hasColumns('products', [
            'id',
            'name',
            'sku',
            'short_description',
            'description',
            'consultation_notes',
            'specifications_json',
            'price',
            'compare_at_price',
            'unit',
            'min_order_qty',
            'stock_qty',
            'status',
            'is_featured',
            'sort_order',
            'created_at',
            'updated_at',
            'deleted_at',
        ]));

        $this->assertTrue(app(SlugRegistry::class)->has('product'));
        $this->assertSame(Product::class, app(TaxonomyRegistry::class)->resolve('product'));
        $this->assertTrue(app(MediaSlotRegistry::class)->has('product.thumbnail'));
        $this->assertTrue(app(MediaSlotRegistry::class)->has('product.gallery'));
        $this->assertTrue(app(SeoModelRegistryContract::class)->has(Product::class));
        $this->assertTrue(app(SeoModelRegistry::class)->has(Product::class));

        $modules = app(PermissionRegistry::class)->all();
        $this->assertArrayHasKey('product', $modules);

        $toolRegistry = app(AgentToolRegistryContract::class);
        $this->assertFalse($toolRegistry->has('product.search'));
        $this->assertFalse($toolRegistry->has('product.get_detail'));
        $this->assertTrue(app(QueryableEntityRegistryContract::class)->has('product'));
    }

    public function test_admin_can_crud_product_with_slug_taxonomy_media_and_seo(): void
    {
        $admin = $this->admin();
        $thumb = $this->makePngMedia($admin, 'thumb.png', 10);
        $galleryA = $this->makePngMedia($admin, 'gal-a.png', 40);
        $galleryB = $this->makePngMedia($admin, 'gal-b.png', 90);

        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'               => 'Hộp Giấy Kraft Nắp Gài',
                'sku'                => 'HG-KRAFT-01',
                'short_description'  => 'Hộp giấy Kraft thân thiện môi trường cho mỹ phẩm và quà tặng.',
                'description'        => 'Chất liệu Kraft Nhật 300gsm bền đẹp, hỗ trợ in Offset sắc nét theo thiết kế riêng.',
                'consultation_notes' => 'Miễn phí lên file khuôn bế khi đặt từ 500 hộp.',
                'specifications'     => [
                    ['label' => 'Chất liệu', 'value' => 'Kraft Nhật 300gsm'],
                    ['label' => 'Thời gian in', 'value' => '3 - 5 ngày làm việc'],
                ],
                'price'              => 4500,
                'compare_at_price'   => 5500,
                'unit'               => 'hộp',
                'min_order_qty'      => 100,
                'stock_qty'          => null,
                'status'             => ProductStatus::Active->value,
                'is_featured'        => true,
                'new_categories'     => ['Hộp Giấy Cao Cấp'],
                'new_tags'           => ['in-hop-giay', 'kraft'],
                'thumbnail_media_id' => $thumb->id,
                'gallery_media_ids'  => [$galleryA->id, $galleryB->id],
                'seo'                => [
                    'focus_keyword'   => 'in hộp giấy kraft',
                    'seo_title'       => 'In Hộp Giấy Kraft Giá Xưởng | Malibu In Ấn',
                    'seo_description' => 'Xưởng in hộp giấy Kraft nắp gài sắc nét, nhận in số lượng ít theo yêu cầu.',
                    'robots_index'    => true,
                    'robots_follow'   => true,
                    'og_title'        => 'Hộp Giấy Kraft Nắp Gài Giá Tốt',
                    'og_description'  => 'In hộp giấy Kraft đẹp chuẩn màu, miễn phí thiết kế khuôn bế.',
                    'og_image_id'     => $galleryA->id,
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sku', 'HG-KRAFT-01')
            ->assertJsonPath('data.slug', 'hop-giay-kraft-nap-gai')
            ->assertJsonPath('data.thumbnail_media_id', $thumb->id)
            ->assertJsonPath('data.gallery_media_ids', [$galleryA->id, $galleryB->id])
            ->assertJsonPath('data.seo.focus_keyword', 'in hộp giấy kraft')
            ->assertJsonPath('data.seo.og_image_id', $galleryA->id);

        $this->assertNotEmpty($createRes->json('data.seo.og_image_url'));

        $productId = (int) $createRes->json('data.id');
        $categoryId = (int) $createRes->json('data.category_ids.0');
        $this->assertGreaterThan(0, $categoryId);

        // Kiểm tra endpoint options & danh sách lọc + status_counts + seo_context.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/product/products/options')
            ->assertOk()
            ->assertJsonCount(3, 'data.statuses')
            ->assertJsonPath('data.seo_context.canonical_prefix', 'product');

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/product/products?search=KRAFT&status=active&category_id={$categoryId}&is_featured=1")
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.status_counts.all', 1)
            ->assertJsonPath('data.status_counts.active', 1)
            ->assertJsonPath('data.items.0.id', $productId);

        // Cập nhật giá, slug, SEO nâng cao (canonical_url, robots) và gỡ 1 ảnh trong gallery.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/product/products/{$productId}", [
                'name'              => 'Hộp Giấy Kraft Cao Cấp V2',
                'slug'              => 'hop-giay-kraft-cao-cap-v2',
                'price'             => 4200,
                'status'            => ProductStatus::Draft->value,
                'gallery_media_ids' => [$galleryB->id],
                'seo'               => [
                    'focus_keyword' => 'hộp giấy kraft v2',
                    'seo_title'     => 'In Hộp Giấy Kraft Giá Xưởng | Malibu In Ấn',
                    'canonical_url' => 'https://malibuprint.vn/san-pham/kraft-v2',
                    'robots_index'  => false,
                    'robots_follow' => true,
                    'og_image_id'   => $thumb->id,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.slug', 'hop-giay-kraft-cao-cap-v2')
            ->assertJsonPath('data.price', 4200)
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.gallery_media_ids', [$galleryB->id])
            ->assertJsonPath('data.seo.focus_keyword', 'hộp giấy kraft v2')
            ->assertJsonPath('data.seo.canonical_url', 'https://malibuprint.vn/san-pham/kraft-v2')
            ->assertJsonPath('data.seo.robots_index', false)
            ->assertJsonPath('data.seo.robots_follow', true)
            ->assertJsonPath('data.seo.og_image_id', $thumb->id);

        // Kiểm tra xem chi tiết, tích hợp SEO endpoint (`seo_resolved`, `Schema Product`, canonical) & xóa mềm.
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/product/products/{$productId}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Hộp Giấy Kraft Cao Cấp V2')
            ->assertJsonPath('data.seo_resolved.title', 'In Hộp Giấy Kraft Giá Xưởng | Malibu In Ấn')
            ->assertJsonPath('data.seo_resolved.canonical', 'https://malibuprint.vn/san-pham/kraft-v2')
            ->assertJsonPath('data.seo_resolved.schema_org.@type', 'Product')
            ->assertJsonPath('data.seo_resolved.schema_org.offers.priceCurrency', 'VND');

        $productModel = Product::query()->with('slug')->findOrFail($productId);
        $productModel->seoMetadata()->update(['canonical_url' => null]);
        $seoWithBase = new \Modules\Seo\Services\SeoMetadataService(['canonical_base_url' => 'https://malibuprint.vn']);
        $resolvedWithBase = $seoWithBase->resolve($productModel->fresh('slug'));
        $this->assertSame('https://malibuprint.vn/product/hop-giay-kraft-cao-cap-v2', $resolvedWithBase['canonical']);
        $this->assertSame('Product', $resolvedWithBase['schema_org']['@type'] ?? null);
        $this->assertEquals(4200, $resolvedWithBase['schema_org']['offers']['price'] ?? null);

        Permission::firstOrCreate(['name' => 'seo.view', 'guard_name' => 'admin']);
        $admin->givePermissionTo('seo.view');
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/seo/meta?seoable_type=product&seoable_id={$productId}")
            ->assertOk()
            ->assertJsonPath('data.meta.focus_keyword', 'hộp giấy kraft v2')
            ->assertJsonPath('data.resolved.title', 'In Hộp Giấy Kraft Giá Xưởng | Malibu In Ấn')
            ->assertJsonPath('data.resolved.schema_org.@type', 'Product');

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/product/products/{$productId}")
            ->assertStatus(204);

        $this->assertSoftDeleted('products', ['id' => $productId]);
    }

    public function test_admin_can_create_update_and_validate_product_variants(): void
    {
        $admin = $this->admin();

        // Bỏ trống SKU mặc định hoặc chỉ có khoảng trắng -> 422 bắt buộc nhập SKU.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'  => 'Sản phẩm thiếu SKU',
                'sku'   => '   ',
                'price' => 10000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);

        // Bật has_variants nhưng không truyền biến thể -> lỗi 422.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'         => 'Hộp Quà Biến Thể',
                'sku'          => 'HQ-VAR-00',
                'price'        => 10000,
                'has_variants' => true,
                'variants'     => [],
            ])
            ->assertStatus(422);

        // Biến thể bỏ trống SKU hoặc trùng SKU mặc định -> lỗi 422.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'         => 'Hộp Quà Thiếu SKU Biến Thể',
                'sku'          => 'HQ-VAR-01',
                'price'        => 10000,
                'has_variants' => true,
                'variants'     => [
                    ['name' => 'Biến thể A', 'sku' => '', 'price' => 10000],
                    ['name' => 'Biến thể B', 'sku' => 'HQ-VAR-01', 'price' => 12000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['variants.0.sku', 'variants.1.sku']);

        // Tạo mới sản phẩm có 2 biến thể.
        $createRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'         => 'Túi Giấy Nhiều Kích Thước',
                'sku'          => 'TG-VAR-00',
                'price'        => 3000,
                'unit'         => 'túi',
                'has_variants' => true,
                'status'       => ProductStatus::Active->value,
                'variants'     => [
                    [
                        'name'          => 'Size Nhỏ 15x20cm',
                        'sku'           => 'TG-VAR-S',
                        'price'         => 3000,
                        'min_order_qty' => 100,
                        'is_default'    => true,
                        'is_active'     => true,
                    ],
                    [
                        'name'          => 'Size Lớn 25x35cm',
                        'sku'           => 'TG-VAR-L',
                        'price'         => 5500,
                        'min_order_qty' => 50,
                        'is_default'    => false,
                        'is_active'     => true,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.has_variants', true)
            ->assertJsonPath('data.variants_count', 2)
            ->assertJsonPath('data.variants.0.sku', 'TG-VAR-S')
            ->assertJsonPath('data.variants.1.sku', 'TG-VAR-L');

        $productId = (int) $createRes->json('data.id');
        $variantAId = (int) $createRes->json('data.variants.0.id');
        $variantBId = (int) $createRes->json('data.variants.1.id');

        // Trùng chéo SKU biến thể của sản phẩm khác vào SKU mặc định sản phẩm mới -> 422.
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'  => 'Sản phẩm trùng SKU biến thể',
                'sku'   => 'TG-VAR-S',
                'price' => 1000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);

        // Tìm sản phẩm theo mã SKU biến thể -> ra đúng sản phẩm cha.
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/product/products?search=TG-VAR-L')
            ->assertOk()
            ->assertJsonPath('data.itemsLength', 1)
            ->assertJsonPath('data.items.0.id', $productId);

        // Đổi thứ tự + hoán đổi SKU giữa 2 biến thể và thêm biến thể thứ 3.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/product/products/{$productId}", [
                'has_variants' => true,
                'variants'     => [
                    [
                        'id'            => $variantBId,
                        'name'          => 'Size Lớn 25x35cm (Ưu tiên)',
                        'sku'           => 'TG-VAR-S',
                        'price'         => 5200,
                        'min_order_qty' => 50,
                        'is_default'    => true,
                        'is_active'     => true,
                    ],
                    [
                        'id'            => $variantAId,
                        'name'          => 'Size Nhỏ 15x20cm',
                        'sku'           => 'TG-VAR-L',
                        'price'         => 2900,
                        'min_order_qty' => 100,
                        'is_default'    => false,
                        'is_active'     => true,
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('data.variants_count', 2)
            ->assertJsonPath('data.variants.0.id', $variantBId)
            ->assertJsonPath('data.variants.0.sort_order', 0)
            ->assertJsonPath('data.variants.1.id', $variantAId)
            ->assertJsonPath('data.variants.1.sort_order', 1);

        // Tra cứu biến thể qua studio.query_data (entity = product).
        $queryTool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $queryCtx = new AgentExecutionContext(
            userId: $admin->id,
            variables: ['allowed_query_entities' => ['product']],
        );
        $toolRes = json_decode($queryTool->execute([
            'entity'   => 'product',
            'id'       => $productId,
            'fields'   => ['id', 'has_variants'],
            'includes' => ['variants'],
        ], $queryCtx), true);
        $this->assertTrue($toolRes['ok']);
        $this->assertTrue($toolRes['items'][0]['has_variants']);
        $this->assertCount(2, $toolRes['items'][0]['variants']);

        // Tắt has_variants -> dọn sạch biến thể của sản phẩm.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/product/products/{$productId}", [
                'has_variants' => false,
                'variants'     => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.has_variants', false)
            ->assertJsonPath('data.variants_count', 0);

        $this->assertDatabaseCount('product_variants', 0);
    }

    public function test_variant_product_allows_null_parent_sku_and_persists_variant_unit(): void
    {
        $admin = $this->admin();

        $variantOnlyRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'         => 'Ly Nhựa Nhiều Dung Tích',
                'sku'          => null,
                'price'        => 0,
                'unit'         => 'cái',
                'has_variants' => true,
                'status'       => ProductStatus::Active->value,
                'variants'     => [
                    [
                        'name'          => '500ml',
                        'sku'           => 'LY-PP-500',
                        'price'         => 1200,
                        'unit'          => 'ly',
                        'min_order_qty' => 500,
                        'is_active'     => true,
                    ],
                ],
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.sku', null)
            ->assertJsonPath('data.price', 1200)
            ->assertJsonPath('data.variants.0.unit', 'ly');

        $variantProductId = (int) $variantOnlyRes->json('data.id');
        $this->assertDatabaseHas('product_variants', [
            'product_id' => $variantProductId,
            'sku'        => 'LY-PP-500',
            'unit'       => 'ly',
        ]);

        // Khi tắt biến thể mà sản phẩm chưa có SKU mặc định -> 422 bắt buộc nhập SKU.
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/product/products/{$variantProductId}", [
                'has_variants' => false,
                'variants'     => [],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['sku']);
    }

    public function test_ai_tools_only_expose_active_products_and_return_consultation_details(): void
    {
        $activeProduct = Product::factory()->create([
            'name'               => 'Túi Giấy Couche Cán Mờ',
            'sku'                => 'TG-COUCHE-99',
            'description'        => 'Túi giấy Couche 250gsm quai dù chắc chắn, phù hợp shop thời trang.',
            'consultation_notes' => 'Báo giá tối ưu cho đơn 300 - 1000 túi.',
            'status'             => ProductStatus::Active->value,
            'is_featured'        => true,
        ]);

        Product::factory()->create([
            'name'   => 'Sản phẩm nháp nội bộ',
            'sku'    => 'DRAFT-00',
            'status' => ProductStatus::Draft->value,
        ]);

        $viewer = $this->admin(['product.view']);
        $queryTool = app(AgentToolRegistryContract::class)->get(QuerySystemDataTool::KEY);
        $queryCtx = new AgentExecutionContext(
            userId: $viewer->id,
            variables: ['allowed_query_entities' => ['product']],
        );

        $searchPayload = json_decode($queryTool->execute([
            'entity'  => 'product',
            'keyword' => 'Couche',
        ], $queryCtx), true);
        $this->assertTrue($searchPayload['ok']);
        $this->assertSame(1, $searchPayload['count']);
        $this->assertSame($activeProduct->id, $searchPayload['items'][0]['id']);

        $draftSearch = json_decode($queryTool->execute([
            'entity'  => 'product',
            'keyword' => 'nháp',
        ], $queryCtx), true);
        $this->assertSame(0, $draftSearch['count']);

        $detailBySku = json_decode($queryTool->execute([
            'entity' => 'product',
            'code'   => 'TG-COUCHE-99',
            'fields' => ['name', 'slug', 'consultation_notes'],
        ], $queryCtx), true);
        $this->assertTrue($detailBySku['ok']);
        $this->assertSame('Báo giá tối ưu cho đơn 300 - 1000 túi.', $detailBySku['items'][0]['consultation_notes']);
        $this->assertSame('tui-giay-couche-can-mo', $detailBySku['items'][0]['slug']);
        $this->assertSame('Túi Giấy Couche Cán Mờ', $detailBySku['items'][0]['name']);
    }

    public function test_permissions_are_enforced_on_product_routes(): void
    {
        $viewerOnly = $this->admin(['product.view']);
        $product = Product::factory()->create();

        $this->actingAs($viewerOnly, 'sanctum')
            ->getJson('/api/v1/admin/product/products')
            ->assertOk();

        $this->actingAs($viewerOnly, 'sanctum')
            ->postJson('/api/v1/admin/product/products', [
                'name'  => 'Sản phẩm test quyền',
                'price' => 1000,
            ])
            ->assertStatus(403);

        $this->actingAs($viewerOnly, 'sanctum')
            ->putJson("/api/v1/admin/product/products/{$product->id}", ['name' => 'Đổi tên'])
            ->assertStatus(403);

        $this->actingAs($viewerOnly, 'sanctum')
            ->deleteJson("/api/v1/admin/product/products/{$product->id}")
            ->assertStatus(403);
    }

    public function test_admin_can_crud_product_services_with_category_scope_and_contract(): void
    {
        $admin = $this->admin();
        $cupCategory = Category::query()->create([
            'name'   => 'In ly',
            'slug'   => 'in-ly',
            'scope'  => 'product',
            'status' => 'active',
        ]);
        $paperCategory = Category::query()->create([
            'name'   => 'In Giấy',
            'slug'   => 'in-giay',
            'scope'  => 'product',
            'status' => 'active',
        ]);

        // Options danh mục sản phẩm cho dịch vụ
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/product/services/options')
            ->assertOk()
            ->assertJsonCount(2, 'data.categories');

        // Thiếu category_ids -> 422
        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/services', [
                'name'  => 'Dịch vụ thiếu danh mục',
                'price' => 200,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_ids']);

        // Tạo 2 dịch vụ cho 2 danh mục khác nhau
        $cupServiceRes = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/services', [
                'name'         => 'In ly 1 màu',
                'price'        => 170,
                'category_ids' => [$cupCategory->id],
                'is_active'    => true,
                'sort_order'   => 1,
            ])
            ->assertCreated()
            ->assertJsonPath('data.name', 'In ly 1 màu')
            ->assertJsonPath('data.price', 170)
            ->assertJsonPath('data.category_ids', [$cupCategory->id]);

        $cupServiceId = (int) $cupServiceRes->json('data.id');

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/admin/product/services', [
                'name'         => 'In lụa túi giấy',
                'price'        => 350,
                'category_ids' => [$paperCategory->id],
                'is_active'    => true,
                'sort_order'   => 2,
            ])
            ->assertCreated();

        // Lọc danh sách theo category_id
        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/product/services?category_id=' . $cupCategory->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.name', 'In ly 1 màu')
            ->assertJsonPath('data.stats.all', 2);

        // Cập nhật giá & gán thêm danh mục
        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/v1/admin/product/services/{$cupServiceId}", [
                'name'         => 'In ly 2 màu',
                'price'        => 250,
                'category_ids' => [$cupCategory->id, $paperCategory->id],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'In ly 2 màu')
            ->assertJsonPath('data.price', 250);

        // Contract trả danh sách chính xác cho module Order
        /** @var ProductServiceDirectoryContract $directory */
        $directory = app(ProductServiceDirectoryContract::class);
        $options = $directory->serviceOptions(true);
        $this->assertCount(2, $options);
        $this->assertInstanceOf(ProductServiceItem::class, ProductServiceItem::find($cupServiceId));

        // Xóa mềm
        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/admin/product/services/{$cupServiceId}")
            ->assertNoContent();
        $this->assertSoftDeleted('product_services', ['id' => $cupServiceId]);
    }

    public function test_core_table_schema_and_dynamic_filters_for_product_list(): void
    {
        $admin = $this->admin();
        $noPermUser = $this->admin([]);

        $this->actingAs($noPermUser, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/product')
            ->assertStatus(403);

        $cat = Category::query()->create([
            'name'   => 'In Ly Core Filter',
            'slug'   => 'in-ly-core-filter',
            'scope'  => 'product',
            'status' => 'active',
        ]);

        $schemaRes = $this->actingAs($admin, 'sanctum')
            ->getJson('/api/v1/admin/core/tables/product')
            ->assertOk()
            ->assertJsonPath('data.scope', 'product');

        $filterKeys = array_column($schemaRes->json('data.filters') ?? [], 'key');
        $this->assertSame(['status', 'category_id', 'is_featured', 'created_from', 'created_to'], $filterKeys);

        $featured = Product::factory()->create([
            'name'        => 'SP Nổi bật Core',
            'is_featured' => true,
            'status'      => ProductStatus::Active->value,
        ]);
        $featured->syncTaxonomyWithNew(['categories' => [$cat->id], 'scope' => 'product']);

        Product::factory()->create([
            'name'        => 'SP Thường Core',
            'is_featured' => false,
            'status'      => ProductStatus::Active->value,
        ]);

        $today = now()->format('Y-m-d');
        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/admin/product/products?category_id={$cat->id}&is_featured=1&created_from={$today}&created_to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.id', $featured->id);
    }
}
