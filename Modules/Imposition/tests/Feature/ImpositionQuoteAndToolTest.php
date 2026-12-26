<?php

namespace Modules\Imposition\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\Core\Contracts\AgentToolRegistryContract;
use Modules\Core\Contracts\SheetPricingDirectoryContract;
use Modules\Identity\Models\User;
use Modules\Imposition\Ai\Tools\ImpositionAnalyzeAndQuoteTool;
use Modules\Imposition\Ai\Tools\ImpositionQuoteTool;
use Modules\Imposition\Database\Seeders\ImpositionSheetPresetSeeder;
use Modules\Imposition\Enums\ImpositionProjectStatus;
use Modules\Imposition\Models\ImpositionProject;
use Modules\OmniInbox\Ai\Presets\SalesConsultantPreset;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;
use Modules\Product\Models\ProductPriceTier;
use Modules\Product\Models\ProductVariant;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class ImpositionQuoteAndToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('core.python_engine.url', 'http://127.0.0.1:8001');
        config()->set('core.python_engine.token', 'quote-test-token');
        (new ImpositionSheetPresetSeeder())->run();
    }

    /**
     * Khởi tạo bộ sản phẩm `DC-A3` mẫu có 3 chất liệu (GIAY, NHUA, TRONG) với bậc giá đóng ở mức 50 tờ
     * để kiểm thử cả trường hợp khớp bậc thường lẫn đơn lớn > 50 tờ kiểu Cơm Nắm.
     *
     * @return array{product: Product, nhua: ProductVariant, giay: ProductVariant, trong: ProductVariant}
     */
    private function seedDcA3Catalog(): array
    {
        $product = Product::query()->create([
            'name'         => 'In Decal Tờ A3 Bế Thành Phẩm',
            'slug'         => 'in-decal-to-a3',
            'sku'          => 'DC-A3',
            'price'        => 25000,
            'unit'         => 'tờ',
            'has_variants' => true,
            'status'       => ProductStatus::Active->value,
        ]);

        $nhua = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name'       => 'Decal Nhựa Chống Nước (Sữa)',
            'sku'        => 'DC-A3-NHUA',
            'price'      => 25000,
            'unit'       => 'tờ',
            'is_default' => true,
            'is_active'  => true,
            'sort_order' => 1,
        ]);

        $giay = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name'       => 'Decal Giấy Thường',
            'sku'        => 'DC-A3-GIAY',
            'price'      => 18000,
            'unit'       => 'tờ',
            'is_active'  => true,
            'sort_order' => 2,
        ]);

        $trong = ProductVariant::query()->create([
            'product_id' => $product->id,
            'name'       => 'Decal Trong Suốt',
            'sku'        => 'DC-A3-TRONG',
            'price'      => 26000,
            'unit'       => 'tờ',
            'is_active'  => true,
            'sort_order' => 3,
        ]);

        // Bậc giá cho Decal Nhựa (cố tình đóng ở 50 tờ để test bảo vệ > 50 tờ)
        foreach ([
            ['min_qty' => 1, 'max_qty' => 10, 'price' => 25000],
            ['min_qty' => 11, 'max_qty' => 20, 'price' => 20000],
            ['min_qty' => 21, 'max_qty' => 50, 'price' => 15000],
        ] as $tier) {
            ProductPriceTier::query()->create([
                'product_id'         => $product->id,
                'product_variant_id' => $nhua->id,
                ...$tier,
            ]);
        }

        // Bậc giá cho Decal Giấy (mở rộng không giới hạn 51+)
        foreach ([
            ['min_qty' => 1, 'max_qty' => 10, 'price' => 18000],
            ['min_qty' => 11, 'max_qty' => 50, 'price' => 14000],
            ['min_qty' => 51, 'max_qty' => null, 'price' => 11000],
        ] as $tier) {
            ProductPriceTier::query()->create([
                'product_id'         => $product->id,
                'product_variant_id' => $giay->id,
                ...$tier,
            ]);
        }

        return ['product' => $product, 'nhua' => $nhua, 'giay' => $giay, 'trong' => $trong];
    }

    public function test_tool_is_registered_in_studio_and_enabled_on_sales_consultant(): void
    {
        $registry = app(AgentToolRegistryContract::class);
        $this->assertTrue($registry->has(ImpositionQuoteTool::KEY));

        $presetDef = (new SalesConsultantPreset())->definition();
        $this->assertContains(ImpositionQuoteTool::KEY, $presetDef['enabled_tools_json']);
    }

    public function test_sheet_pricing_contract_matches_materials_and_handles_over_50_sheets(): void
    {
        $catalog = $this->seedDcA3Catalog();
        $pricing = app(SheetPricingDirectoryContract::class);

        // 7 tờ Decal Nhựa chống nước → khớp bậc 1–10 = 25.000đ/tờ
        $small = $pricing->resolveSheetPrice('decal nhựa chống nước', 7);
        $this->assertTrue($small->found);
        $this->assertSame($catalog['nhua']->id, $small->productVariantId);
        $this->assertSame(25000.0, $small->unitPrice);
        $this->assertSame(175000.0, $small->subtotal);
        $this->assertFalse($small->matchedTier['is_overflow_fallback']);

        // 60 tờ Decal Nhựa (> 50 tờ, vượt bậc đóng 21–50) → tự áp bậc sỉ cao nhất 15.000đ/tờ + có cảnh báo minh bạch
        $large = $pricing->resolveSheetPrice('NHUA', 60);
        $this->assertTrue($large->found);
        $this->assertSame(15000.0, $large->unitPrice);
        $this->assertSame(900000.0, $large->subtotal);
        $this->assertTrue($large->matchedTier['is_overflow_fallback']);
        $this->assertNotEmpty($large->warnings);

        // 60 tờ Decal Giấy → khớp bậc mở 51+ = 11.000đ/tờ, không có cảnh báo
        $paperLarge = $pricing->resolveSheetPrice('GIAY', 60);
        $this->assertSame($catalog['giay']->id, $paperLarge->productVariantId);
        $this->assertSame(11000.0, $paperLarge->unitPrice);
        $this->assertSame(660000.0, $paperLarge->subtotal);
        $this->assertEmpty($paperLarge->warnings);
    }

    public function test_tool_quotes_single_item_and_multi_flavor_com_nam_separate_sheets_accurately(): void
    {
        $catalog = $this->seedDcA3Catalog();

        Http::fake(static function ($request) {
            $body = $request->data();
            $items = $body['items'] ?? null;

            // Ca 2: Đơn Cơm Nắm nhiều vị 50x50mm (40 con/tờ, tách riêng tờ từng vị)
            if (is_array($items) && $items !== []) {
                $breakdown = [];
                $totalSheets = 0;
                $totalReq = 0;
                $totalAct = 0;
                foreach ($items as $it) {
                    $qty = (int) $it['quantity'];
                    $sheets = (int) ceil($qty / 40);
                    $actual = $sheets * 40;
                    $totalSheets += $sheets;
                    $totalReq += $qty;
                    $totalAct += $actual;
                    $breakdown[] = [
                        'label'           => $it['label'],
                        'requested_qty'   => $qty,
                        'items_per_sheet' => 40,
                        'sheets_needed'   => $sheets,
                        'actual_qty'      => $actual,
                        'surplus_qty'     => $actual - $qty,
                    ];
                }

                return Http::response([
                    'ok'                => true,
                    'elapsed_ms'        => 0.32,
                    'effective_item_mm' => ['shape' => 'rectangle', 'width_mm' => 50.0, 'height_mm' => 50.0],
                    'selected_strategy' => 'grid_0',
                    'items_per_sheet'   => 40,
                    'utilization_percent' => 72.15,
                    'plan' => [
                        'mode'                  => 'multi_item',
                        'multi_item_policy'     => $body['multi_item_policy'] ?? 'separate_sheets',
                        'total_requested_items' => $totalReq,
                        'total_sheets'          => $totalSheets,
                        'total_actual_items'    => $totalAct,
                        'total_surplus_items'   => $totalAct - $totalReq,
                        'waste_percent'         => round((($totalAct - $totalReq) / $totalAct) * 100, 2),
                        'breakdown'             => $breakdown,
                    ],
                    'placements' => [],
                ], 200);
            }

            // Ca 1: 1 mẫu tròn Ø42mm (72 con/tờ)
            $qty = (int) ($body['quantity'] ?? 72);
            $sheets = (int) ceil($qty / 72);
            $actual = $sheets * 72;

            return Http::response([
                'ok'                  => true,
                'elapsed_ms'          => 0.45,
                'effective_item_mm'   => ['shape' => 'circle', 'width_mm' => 42.0, 'height_mm' => 42.0],
                'selected_strategy'   => 'honeycomb_h',
                'items_per_sheet'     => 72,
                'utilization_percent' => 71.95,
                'plan' => [
                    'mode'                  => 'single',
                    'multi_item_policy'     => 'separate_sheets',
                    'total_requested_items' => $qty,
                    'total_sheets'          => $sheets,
                    'total_actual_items'    => $actual,
                    'total_surplus_items'   => $actual - $qty,
                    'waste_percent'         => round((($actual - $qty) / $actual) * 100, 2),
                    'breakdown'             => [[
                        'label'           => 'Mẫu 1',
                        'requested_qty'   => $qty,
                        'items_per_sheet' => 72,
                        'sheets_needed'   => $sheets,
                        'actual_qty'      => $actual,
                        'surplus_qty'     => $actual - $qty,
                    ]],
                ],
                'placements' => [],
            ], 200);
        });

        $tool = app(AgentToolRegistryContract::class)->get(ImpositionQuoteTool::KEY);
        $this->assertNotNull($tool);
        $ctx = new AgentExecutionContext(userId: 1);

        // Ca 1: 1 mẫu — 500 tem tròn 42mm Decal Nhựa → 72 con/tờ, 7 tờ × 25.000đ = 175.000đ
        $singleJson = $tool->execute([
            'shape'    => 'tròn',
            'width_mm' => 42,
            'material' => 'decal nhựa chống nước',
            'quantity' => 500,
        ], $ctx);
        $single = json_decode($singleJson, true);

        $this->assertTrue($single['ok'], (string) ($single['error'] ?? json_encode($single)));
        $this->assertSame(72, $single['layout']['items_per_sheet']);
        $this->assertSame(7, $single['sheets_plan']['total_sheets']);
        $this->assertSame(504, $single['sheets_plan']['total_actual_items']);
        $this->assertSame(25000, (int) $single['pricing']['unit_price_per_sheet']);
        $this->assertSame(175000, (int) $single['pricing']['total_amount']);
        $this->assertSame($catalog['nhua']->id, $single['draft_order_hint']['product_variant_id']);
        $this->assertSame(7, $single['draft_order_hint']['quantity']);

        // Ca 2: Đơn nhiều vị kiểu Cơm Nắm (5 vị cùng size 50x50mm, 40 con/tờ, tách tờ từng vị → tổng 60 tờ > 50 tờ)
        $comNamJson = $tool->execute([
            'shape'      => 'vuông',
            'width_mm'   => 50,
            'height_mm'  => 50,
            'material'   => 'NHUA',
            'items_json' => json_encode([
                ['label' => 'Vị Bò Sốt Tiêu', 'quantity' => 500],   // 13 tờ
                ['label' => 'Vị Cá Ngừ Mayo', 'quantity' => 420],   // 11 tờ
                ['label' => 'Vị Gà Teriyaki', 'quantity' => 350],   // 9 tờ
                ['label' => 'Vị Trứng Muối', 'quantity' => 600],    // 15 tờ
                ['label' => 'Vị Xúc Xích', 'quantity' => 450],      // 12 tờ
            ], JSON_UNESCAPED_UNICODE),
        ], $ctx);
        $comNam = json_decode($comNamJson, true);

        $this->assertTrue($comNam['ok']);
        $this->assertSame('multi_item', $comNam['sheets_plan']['mode']);
        $this->assertSame('separate_sheets', $comNam['sheets_plan']['multi_item_policy']);
        $this->assertSame(60, $comNam['sheets_plan']['total_sheets']);
        $this->assertSame(2400, $comNam['sheets_plan']['total_actual_items']);
        $this->assertCount(5, $comNam['sheets_plan']['breakdown']);
        $this->assertSame(15000, (int) $comNam['pricing']['unit_price_per_sheet']);
        $this->assertSame(900000, (int) $comNam['pricing']['total_amount']);
        $this->assertSame(60, $comNam['draft_order_hint']['quantity']);
        $this->assertStringContainsString('Vị Bò Sốt Tiêu: 13 tờ', $comNam['draft_order_hint']['note_summary']);

        // Xác minh luôn REST endpoint POST /api/v1/admin/imposition/quote
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user = User::query()->create([
            'name'     => 'Quote Tester',
            'email'    => 'quote-tester@example.test',
            'password' => Hash::make('secret123'),
        ]);
        Permission::firstOrCreate(['name' => 'imposition.view', 'guard_name' => 'admin']);
        $user->givePermissionTo('imposition.view');

        $this->withHeaders(['Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken])
            ->postJson('/api/v1/admin/imposition/quote', [
                'shape'    => 'circle',
                'width_mm' => 42,
                'material' => 'GIAY',
                'quantity' => 500,
            ])
            ->assertOk()
            ->assertJsonPath('data.sheets_plan.total_sheets', 7)
            ->assertJsonPath('data.pricing.unit_price_per_sheet', 18000)
            ->assertJsonPath('data.pricing.total_amount', 126000);
    }

    public function test_analyze_and_quote_image_tool_creates_and_reuses_draft_project_without_exporting_pdf(): void
    {
        $this->seedDcA3Catalog();

        $tempRoot = storage_path('framework/testing/imposition_t6_' . uniqid('', true));
        \Illuminate\Support\Facades\File::ensureDirectoryExists($tempRoot);
        config()->set('imposition.storage.root', $tempRoot);

        $sampleImgAbs = $tempRoot . DIRECTORY_SEPARATOR . 'customer_logo.png';
        \Illuminate\Support\Facades\File::put(
            $sampleImgAbs,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='),
        );

        try {
            $registry = app(AgentToolRegistryContract::class);
            $this->assertTrue($registry->has(ImpositionAnalyzeAndQuoteTool::KEY));

            Http::fake([
                'http://127.0.0.1:8001/api/imposition/items/analyze' => function ($req) use ($tempRoot) {
                    $b = $req->data();
                    $usedCache = ! empty($b['cached_mask_path']);
                    $proc = $usedCache ? (string) $b['cached_processed_path'] : (string) $b['output_processed_path'];
                    $mask = $usedCache ? (string) $b['cached_mask_path'] : (string) $b['output_mask_path'];
                    $clientPrev = (string) ($b['output_client_preview_path'] ?? '');
                    $techProof = (string) ($b['output_tech_proof_path'] ?? '');

                    foreach ([$proc, $mask, $clientPrev, $techProof] as $rel) {
                        if ($rel !== '') {
                            $abs = $tempRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                            \Illuminate\Support\Facades\File::ensureDirectoryExists(dirname($abs));
                            \Illuminate\Support\Facades\File::put($abs, 'png-bytes');
                        }
                    }

                    $w = (float) ($b['width_mm'] ?? 42.0);

                    return Http::response([
                        'trim_width_px'       => 840,
                        'trim_height_px'      => 840,
                        'artwork_width_mm'    => $w - 2.0,
                        'artwork_height_mm'   => $w - 2.0,
                        'cut_width_mm'        => $w,
                        'cut_height_mm'       => $w,
                        'effective_dpi'       => 533.4,
                        'dpi_status'          => 'good',
                        'dpi_warning'         => null,
                        'detected_shape'      => 'circle',
                        'processed_path'      => $proc,
                        'mask_path'           => $mask,
                        'used_cached_mask'    => $usedCache,
                        'client_preview_path' => $clientPrev ?: null,
                        'tech_proof_path'     => $techProof ?: null,
                        'contour_polygon_mm'  => [[0, 0], [$w, 0], [$w, $w], [0, $w]],
                        'contour_svg_path'    => 'M 0 0 C 10 0 20 0 42 0 Z',
                        'contour_viewbox_mm'  => ['width' => $w, 'height' => $w],
                        'bezier_paths'        => [],
                        'anchor_count'        => 4,
                        'validation'          => ['valid' => true, 'warnings' => [], 'blocking_errors' => []],
                    ], 200);
                },
                'http://127.0.0.1:8001/api/imposition/layout/calculate' => Http::response([
                    'ok'                  => true,
                    'elapsed_ms'          => 1.2,
                    'effective_item_mm'   => ['shape' => 'circle', 'width_mm' => 42.0, 'height_mm' => 42.0],
                    'selected_strategy'   => 'honeycomb_h',
                    'items_per_sheet'     => 77,
                    'utilization_percent' => 76.97,
                    'plan' => [
                        'mode'                  => 'single',
                        'multi_item_policy'     => 'separate_sheets',
                        'total_requested_items' => 500,
                        'total_sheets'          => 7,
                        'total_actual_items'    => 539,
                        'total_surplus_items'   => 39,
                        'breakdown'             => [],
                    ],
                    'placements' => [],
                ], 200),
            ]);

            $tool = $registry->get(ImpositionAnalyzeAndQuoteTool::KEY);
            $ctx = new AgentExecutionContext(userId: 1);

            // Lần 1: tạo phiên bình nháp từ ảnh mẫu
            $res1 = json_decode($tool->execute([
                'image_path' => 'customer_logo.png',
                'width_mm'   => 42,
                'offset_mm'  => 1,
                'quantity'   => 500,
                'material'   => 'NHUA',
                'title'      => 'Tem Bánh Bò Khách Gửi',
            ], $ctx), true);

            $this->assertTrue($res1['ok'], (string) ($res1['error'] ?? json_encode($res1)));
            $this->assertSame(77, $res1['layout']['items_per_sheet']);
            $this->assertSame(7, $res1['sheets_plan']['total_sheets']);
            $this->assertSame(175000, (int) $res1['pricing']['total_amount']);
            $this->assertNotEmpty($res1['proof_images']['client_preview_url']);
            $this->assertNotEmpty($res1['proof_images']['tech_proof_url']);

            $project = ImpositionProject::query()->findOrFail($res1['project_id']);
            $this->assertSame(ImpositionProjectStatus::LayoutReady, $project->status);
            // Cam kết KHÔNG tự xuất file PDF/PLT sản xuất trong bước báo giá
            $this->assertNull($project->export_pdf_path);
            $this->assertNull($project->export_plt_path);

            // Lần 2: khách đổi kích thước 45mm với đúng project_id cũ -> cập nhật lại đúng phiên nháp đó, dùng cache mask!
            $res2 = json_decode($tool->execute([
                'project_id' => $project->id,
                'width_mm'   => 45,
                'offset_mm'  => 1,
                'quantity'   => 500,
                'material'   => 'NHUA',
            ], $ctx), true);

            $this->assertTrue($res2['ok']);
            $this->assertSame($project->id, $res2['project_id']);
            $this->assertTrue($res2['item_analysis']['used_cached_mask']);
            $this->assertSame(1, ImpositionProject::query()->count());
        } finally {
            \Illuminate\Support\Facades\File::deleteDirectory($tempRoot);
        }
    }
}
