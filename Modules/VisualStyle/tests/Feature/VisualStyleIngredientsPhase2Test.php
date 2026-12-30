<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Mockery;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\Ingredients\ApprovedDesignIngestionService;
use Modules\VisualStyle\Services\Ingredients\DesignIngredientQueryBuilder;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDiscoveryService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientImageDownloader;
use Modules\VisualStyle\Services\VisualReferenceService;
use Modules\VisualStyle\Services\VisualStyleAggregationService;
use Modules\VisualStyle\Services\VisualStyleAnalyzerService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử toàn diện Giai đoạn 2 (PLAN-VISUAL-STYLE-INGREDIENTS):
 * - Task 2.1: 5 ngăn `VisualIngredientCategory`, vai trò `background_only` /
 *   `decoration_only`, migration cột mới & cô lập trường bề mặt khi tổng hợp DNA.
 * - Task 2.2: `ApprovedDesignIngestionService` lọc trùng `pHash`, khóa cứng
 *   `allow_image_gen_ref = false`, gột sạch SĐT/thương hiệu khách cũ & gợi ý
 *   gắn Style có sẵn hoặc tạo Style nháp 8 DNA.
 * - Task 2.3: `DesignIngredientQueryBuilder` & `VisualIngredientDiscoveryService`
 *   tìm chủ đề phẳng, tìm ảnh tương tự qua Google Lens `/lens`, chống SSRF và
 *   tải lưu hàng loạt ở chế độ 0đ LLM.
 * =====================================================================
 */
class VisualStyleIngredientsPhase2Test extends TestCase
{
    use RefreshDatabase;

    private function createRealPngBytes(int $r = 245, int $g = 238, int $b = 215): string
    {
        $im = imagecreatetruecolor(24, 24);
        $bg = imagecolorallocate($im, $r, $g, $b);
        imagefilledrectangle($im, 0, 0, 23, 23, $bg);
        ob_start();
        imagepng($im);
        $bytes = (string) ob_get_clean();
        imagedestroy($im);

        return $bytes;
    }

    private function storeRealMediaAsset(string $title, int $r = 245, int $g = 238, int $b = 215): MediaAsset
    {
        /** @var StoreGeneratedMediaAction $action */
        $action = app(StoreGeneratedMediaAction::class);

        return $action->executeContent(
            $this->createRealPngBytes($r, $g, $b),
            new StoreGeneratedMediaDto(
                tmpPath: '',
                kind: MediaAsset::KIND_IMAGE,
                title: $title,
                folder: 'test-approved-orders',
                visibility: 'public',
                dedupe: false,
            ),
        );
    }

    public function test_task_2_1_categories_default_roles_and_background_only_aggregation_surface_isolation(): void
    {
        Storage::fake('public');

        $this->assertSame(VisualReferenceRole::Overall, VisualIngredientCategory::FullDesign->defaultRole());
        $this->assertSame(VisualReferenceRole::TypographyOnly, VisualIngredientCategory::Typography->defaultRole());
        $this->assertSame(VisualReferenceRole::LayoutOnly, VisualIngredientCategory::LayoutFrame->defaultRole());
        $this->assertSame(VisualReferenceRole::BackgroundOnly, VisualIngredientCategory::BackgroundTexture->defaultRole());
        $this->assertSame(VisualReferenceRole::DecorationOnly, VisualIngredientCategory::DecorationMotif->defaultRole());

        /** @var VisualReferenceService $refService */
        $refService = app(VisualReferenceService::class);
        /** @var VisualStyleAggregationService $aggregator */
        $aggregator = app(VisualStyleAggregationService::class);

        $style = VisualStyle::query()->create([
            'name'           => 'Style Ảnh & Tem Phối Hợp',
            'design_type'    => VisualDesignType::ProductPhoto->value,
            'schema_version' => '2.0',
            'dna_json'       => [
                'camera'      => [
                    'lens_type'         => '85mm',
                    'photography_style' => 'commercial_product',
                    'surface_texture'   => 'smooth',
                ],
                'environment' => ['background_type' => 'solid', 'frame_style' => 'none'],
                'decoration'  => ['density' => 'none', 'motif_groups' => []],
            ],
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
        ]);

        // Chất liệu ngăn Nền (`background_texture`, nguồn Pinterest -> mặc định allow_image_gen_ref = false)
        $bgRef = $refService->createReference([
            'media_asset_id'      => $this->storeRealMediaAsset('Kraft Background')->id,
            'title'               => 'Nền giấy Kraft vintage',
            'ingredient_category' => VisualIngredientCategory::BackgroundTexture->value,
            'source_type'         => VisualReferenceSource::Pinterest->value,
            'external_source_id'  => 'pinterest:99887766',
            'tags'                => ['kraft', 'vintage'],
            'status'              => VisualReference::STATUS_READY,
        ]);

        $this->assertFalse($bgRef->allow_image_gen_ref);
        $this->assertSame(VisualReferenceUsageScope::LibraryShared->value, $bgRef->usage_scope);
        $this->assertSame('Nền giấy Kraft vintage', $bgRef->title);
        $this->assertSame(['kraft', 'vintage'], $bgRef->tags_json);

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $bgRef->id,
            'reference_revision'  => 1,
            'schema_version'      => '2.0',
            'raw_dna_json'        => [
                'environment' => [
                    'background_type' => 'textured',
                    'frame_style'     => 'double_line',
                ],
                'camera'      => [
                    'lens_type'         => '24mm', // PHẢI BỊ CHẶN — không được đè 85mm của Style!
                    'photography_style' => 'street_documentary', // PHẢI BỊ CHẶN!
                    'surface_texture'   => 'kraft',
                    'texture_intensity' => 'medium',
                ],
                'typography'  => [
                    'font_group' => 'calligraphy', // Ngoài phạm vi `background_only` -> không học!
                ],
            ],
        ]);

        // Không truyền `role` -> tự động suy ra `background_only` từ `ingredient_category`
        $bgLink = $refService->attachToStyle($style, $bgRef);
        $this->assertSame(VisualReferenceRole::BackgroundOnly->value, $bgLink->role);

        // Chất liệu ngăn Họa tiết (`decoration_motif`)
        $decoRef = $refService->createReference([
            'media_asset_id'      => $this->storeRealMediaAsset('Botanical Leaves')->id,
            'title'               => 'Họa tiết lá trà xanh',
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'source_type'         => VisualReferenceSource::WebSearch->value,
            'status'              => VisualReference::STATUS_READY,
        ]);
        $this->assertFalse($decoRef->allow_image_gen_ref);

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $decoRef->id,
            'reference_revision'  => 1,
            'schema_version'      => '2.0',
            'raw_dna_json'        => [
                'decoration' => [
                    'density'      => 'sparse',
                    'placement'    => 'corners',
                    'motif_groups' => ['leaves', 'floral'],
                ],
            ],
        ]);
        $decoLink = $refService->attachToStyle($style, $decoRef);
        $this->assertSame(VisualReferenceRole::DecorationOnly->value, $decoLink->role);

        $aggregated = $aggregator->aggregateToDraft($style);
        $draft = $aggregated['draft_dna'];

        // Học đúng environment + bề mặt camera + decoration, giữ nguyên 85mm & commercial_product
        $this->assertSame('textured', $draft['environment']['background_type']);
        $this->assertSame('double_line', $draft['environment']['frame_style']);
        $this->assertSame('kraft', $draft['camera']['surface_texture']);
        $this->assertSame('medium', $draft['camera']['texture_intensity']);
        $this->assertSame('85mm', $draft['camera']['lens_type']);
        $this->assertSame('commercial_product', $draft['camera']['photography_style']);
        $this->assertSame(['leaves', 'floral'], $draft['decoration']['motif_groups']);
        $this->assertArrayNotHasKey('font_group', $draft['typography'] ?? []);
    }

    public function test_task_2_2_approved_design_ingestion_locks_privacy_deduplicates_phash_and_creates_clean_draft_style(): void
    {
        Storage::fake('public');

        $asset1 = $this->storeRealMediaAsset('Tem Chut Healthy Don 501', 248, 244, 224);
        $asset2 = $this->storeRealMediaAsset('Tem Chut Healthy Doi SDT Don 502', 247, 244, 224);

        $pythonMock = Mockery::mock(VisualStylePythonClient::class);
        $pythonMock->shouldReceive('analyzeImageBase64')
            ->twice()
            ->andReturn(
                [
                    'sha256'  => 'aaa111222333444555666777888999000aaabbbcccdddeeefff1112223334445',
                    'phash'   => 'f0f0a5a5c3c30f0f',
                    'dhash'   => 'e1e1b4b4d2d21e1e',
                    'palette' => [
                        ['hex' => '#F8F4E0', 'lab' => [96.2, -1.2, 8.4], 'ratio' => 0.65],
                        ['hex' => '#1E4620', 'lab' => [26.4, -18.5, 14.1], 'ratio' => 0.25],
                    ],
                ],
                [
                    'sha256'  => 'bbb999888777666555444333222111000ffffeeeeddddccccbbbbaaaa9998887',
                    'phash'   => 'f0f0a5a5c3c30f0e', // chỉ lệch 1 bit pHash (đổi SĐT trên cùng mẫu tem)
                    'dhash'   => 'e1e1b4b4d2d21e1f',
                    'palette' => [
                        ['hex' => '#F8F4E0', 'lab' => [96.2, -1.2, 8.4], 'ratio' => 0.65],
                    ],
                ],
            );

        $pythonMock->shouldReceive('checkDuplicates')
            ->twice()
            ->andReturnUsing(static function (array $hashes, array $candidates): array {
                if ($candidates === []) {
                    return ['exact_duplicates' => [], 'near_duplicates' => [], 'elapsed_ms' => 1.2];
                }

                return [
                    'exact_duplicates' => [],
                    'near_duplicates'  => [[
                        'id'             => $candidates[0]['id'],
                        'match_type'     => 'near_hash',
                        'phash_distance' => 1,
                        'dhash_distance' => 1,
                        'similarity'     => 0.984,
                    ]],
                    'elapsed_ms' => 1.5,
                ];
            });
        $this->app->instance(VisualStylePythonClient::class, $pythonMock);

        $analyzerMock = Mockery::mock(VisualStyleAnalyzerService::class);
        $analyzerMock->shouldReceive('analyzeReferenceV2')
            ->once()
            ->andReturnUsing(static function (VisualReference $ref): VisualReferenceAnalysis {
                $dna = [
                    'schema_version'       => '2.0',
                    'design_type'          => 'print_label',
                    'composition'          => ['layout_mode' => 'badge', 'alignment' => 'center'],
                    'environment'          => ['background_type' => 'solid', 'frame_style' => 'double_line'],
                    'color_mood'           => ['palette_hex' => ['#F8F4E0', '#1E4620'], 'mood_group' => 'fresh'],
                    'typography'           => ['font_group' => 'rounded_sans', 'weight' => 'bold'],
                    'illustration'         => ['technique' => 'watercolor', 'stylization' => 'minimal_stylized'],
                    'decoration'           => ['density' => 'sparse', 'motif_groups' => ['leaves']],
                    'style_summary'        => 'Tem nhãn trà thảo mộc nền kem viền đôi xanh lá của quán CHÚT HEALTHY hotline 0978 068 449',
                    'style_constraints'    => 'Giữ khung viền đôi sạch, không chép tên CHÚT HEALTHY hay số 0978068449',
                    'category_suggestions' => ['Tem nhãn F&B', 'CHÚT HEALTHY'],
                    'tag_suggestions'      => ['botanical', 'nền kem', '0978 068 449'],
                    'content_exclusions'   => [
                        'brand_names'   => ['CHÚT HEALTHY'],
                        'contact_info'  => ['0978 068 449', '0978068449'],
                        'product_names' => ['Một chút thương một chút lành'],
                    ],
                ];

                $analysis = VisualReferenceAnalysis::query()->create([
                    'visual_reference_id'     => $ref->id,
                    'reference_revision'      => $ref->revision,
                    'schema_version'          => '2.0',
                    'raw_dna_json'            => $dna,
                    'content_exclusions_json' => $dna['content_exclusions'],
                    'confidence'              => 0.96,
                    'is_stale'                => false,
                ]);
                $ref->update(['status' => VisualReference::STATUS_READY]);

                return $analysis;
            });
        $this->app->instance(VisualStyleAnalyzerService::class, $analyzerMock);

        /** @var ApprovedDesignIngestionService $ingestion */
        $ingestion = app(ApprovedDesignIngestionService::class);

        // 1. Nạp mẫu khách chốt đầu tiên (kho chưa có Style nào -> gợi ý & tự tạo Style nháp sạch)
        $res1 = $ingestion->ingestApprovedDesign([
            'media_asset_id'          => $asset1->id,
            'order_id'                => 501,
            'title'                   => 'Mẫu tem thảo mộc viền đôi xanh rêu',
            'design_type'             => 'print_label',
            'auto_create_draft_style' => true,
            'draft_style_name'        => 'Tem Thảo Mộc CHÚT HEALTHY 0978 068 449',
        ]);

        $this->assertSame('ingested', $res1['status']);
        /** @var VisualReference $ref1 */
        $ref1 = $res1['reference'];
        $this->assertSame(VisualReferenceSource::ApprovedOrder->value, $ref1->source_type);
        $this->assertSame(VisualIngredientCategory::FullDesign->value, $ref1->ingredient_category);
        $this->assertSame(501, $ref1->order_id);
        $this->assertFalse($ref1->allow_image_gen_ref);
        $this->assertSame('create_draft_style', $res1['recommendation']['action']);

        /** @var VisualStyle $draftStyle */
        $draftStyle = $res1['created_draft_style'];
        $this->assertNotNull($draftStyle);
        $this->assertSame(VisualStyleStatus::Draft->value, $draftStyle->status);
        $this->assertFalse((bool) $draftStyle->is_enabled);

        // Kiểm tra tuyệt đối KHÔNG rò rỉ tên thương hiệu khách cũ hay SĐT vào Style nháp!
        $this->assertStringNotContainsStringIgnoringCase('CHÚT HEALTHY', $draftStyle->name);
        $this->assertStringNotContainsString('0978', $draftStyle->name);
        $this->assertStringNotContainsStringIgnoringCase('CHÚT HEALTHY', (string) $draftStyle->description);
        $this->assertStringNotContainsString('0978', (string) $draftStyle->description);
        $this->assertStringNotContainsStringIgnoringCase('CHÚT HEALTHY', (string) ($draftStyle->dna_json['style_summary'] ?? ''));

        // 2. Nạp tiếp đơn #502 dùng lại cùng mẫu chỉ đổi SĐT (lệch 1 bit pHash) -> tự chặn trùng!
        $res2 = $ingestion->ingestApprovedDesign([
            'media_asset_id' => $asset2->id,
            'order_id'       => 502,
            'design_type'    => 'print_label',
        ]);

        $this->assertSame('duplicate_skipped', $res2['status']);
        $this->assertSame('near_phash', $res2['duplicate_type']);
        $this->assertSame($ref1->id, $res2['duplicate_of_id']);
        $this->assertSame(1, VisualReference::query()->count());
    }

    public function test_task_2_2_recommends_attaching_when_existing_active_style_matches_highly(): void
    {
        Storage::fake('public');

        // Tạo sẵn 1 VisualStyle Active có cùng DNA tem nhãn thảo mộc nền kem viền đôi
        $existingStyle = VisualStyle::query()->create([
            'name'           => 'Tem Thảo Mộc Viền Đôi Kem Xanh',
            'description'    => 'Phong cách tem nhãn thảo mộc nền kem viền đôi màu xanh lá và họa tiết lá màu nước',
            'design_type'    => VisualDesignType::PrintLabel->value,
            'schema_version' => '2.0',
            'dna_json'       => [
                'composition'  => ['layout_mode' => 'badge', 'alignment' => 'center'],
                'environment'  => ['background_type' => 'solid', 'frame_style' => 'double_line'],
                'color_mood'   => ['palette_hex' => ['#F8F4E0', '#1E4620'], 'mood_group' => 'fresh'],
                'typography'   => ['font_group' => 'rounded_sans', 'weight' => 'bold'],
                'illustration' => ['technique' => 'watercolor', 'stylization' => 'minimal_stylized'],
                'decoration'   => ['density' => 'sparse', 'motif_groups' => ['leaves']],
                'style_summary'=> 'Phong cách tem nhãn thảo mộc nền kem viền đôi xanh lá lá màu nước',
            ],
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
        ]);

        $asset = $this->storeRealMediaAsset('Approved Order Matching Existing Style', 248, 244, 224);

        $pythonMock = Mockery::mock(VisualStylePythonClient::class);
        $pythonMock->shouldReceive('analyzeImageBase64')->once()->andReturn([
            'sha256'  => hash('sha256', 'unique-approved-order-3'),
            'phash'   => '1122334455667788',
            'dhash'   => '8877665544332211',
            'palette' => [
                ['hex' => '#F8F4E0', 'lab' => [96.2, -1.2, 8.4], 'ratio' => 0.70],
                ['hex' => '#1E4620', 'lab' => [26.4, -18.5, 14.1], 'ratio' => 0.30],
            ],
        ]);
        $pythonMock->shouldReceive('checkDuplicates')->once()->andReturn([
            'exact_duplicates' => [],
            'near_duplicates'  => [],
            'elapsed_ms'       => 0.5,
        ]);
        $this->app->instance(VisualStylePythonClient::class, $pythonMock);

        $analyzerMock = Mockery::mock(VisualStyleAnalyzerService::class);
        $analyzerMock->shouldReceive('analyzeReferenceV2')
            ->once()
            ->andReturnUsing(static function (VisualReference $ref): VisualReferenceAnalysis {
                $dna = [
                    'schema_version' => '2.0',
                    'design_type'    => 'print_label',
                    'composition'    => ['layout_mode' => 'badge', 'alignment' => 'center'],
                    'environment'    => ['background_type' => 'solid', 'frame_style' => 'double_line'],
                    'color_mood'     => ['palette_hex' => ['#F8F4E0', '#1E4620'], 'mood_group' => 'fresh'],
                    'typography'     => ['font_group' => 'rounded_sans', 'weight' => 'bold'],
                    'illustration'   => ['technique' => 'watercolor', 'stylization' => 'minimal_stylized'],
                    'decoration'     => ['density' => 'sparse', 'motif_groups' => ['leaves']],
                    'style_summary'  => 'Phong cách tem nhãn thảo mộc nền kem viền đôi xanh lá lá màu nước',
                ];
                $analysis = VisualReferenceAnalysis::query()->create([
                    'visual_reference_id' => $ref->id,
                    'reference_revision'  => 1,
                    'schema_version'      => '2.0',
                    'raw_dna_json'        => $dna,
                    'confidence'          => 0.95,
                    'is_stale'            => false,
                ]);
                $ref->update(['status' => VisualReference::STATUS_READY]);

                return $analysis;
            });
        $this->app->instance(VisualStyleAnalyzerService::class, $analyzerMock);

        /** @var ApprovedDesignIngestionService $ingestion */
        $ingestion = app(ApprovedDesignIngestionService::class);

        $res = $ingestion->ingestApprovedDesign([
            'media_asset_id'            => $asset->id,
            'order_id'                  => 777,
            'design_type'               => 'print_label',
            'similarity_threshold'      => 0.70,
            'auto_attach_matched_style' => true,
        ]);

        $this->assertSame('ingested', $res['status']);
        $this->assertSame('attach_existing_style', $res['recommendation']['action']);
        $this->assertSame($existingStyle->id, $res['recommendation']['recommended_style_id']);
        $this->assertNotNull($res['attached_link']);
        $this->assertSame($existingStyle->id, $res['attached_link']->visual_style_id);
    }

    public function test_task_2_3_query_builder_visual_lens_and_zero_llm_selective_import(): void
    {
        Storage::fake('public');
        config(['coreai.web_search.serper.api_key' => 'test-serper-key']);

        /** @var DesignIngredientQueryBuilder $qb */
        $qb = app(DesignIngredientQueryBuilder::class);
        $built = $qb->build('hoa lá dễ thương', VisualIngredientCategory::DecorationMotif, 'pinterest.com');

        $this->assertSame('decoration_motif', $built['category']);
        $this->assertSame('pinterest.com', $built['site_filter']);
        $this->assertStringContainsString('floral botanical leaves', $built['query']);
        $this->assertStringContainsString('cute pastel', $built['query']);
        $this->assertStringContainsString('flat vector doodle', $built['query']);
        $this->assertContains('mockup', $built['exclude_terms']);
        $this->assertContains('bottle', $built['exclude_terms']);

        $pngBytes = $this->createRealPngBytes(250, 220, 230);

        Http::preventStrayRequests();
        Http::fake([
            'google.serper.dev/images' => Http::response([
                'credits' => 1,
                'images'  => [
                    [
                        'title'        => 'Cute Pastel Floral Doodle Elements',
                        'imageUrl'     => 'https://i.pinimg.com/originals/aa/bb/cc/aabbcc11.png',
                        'thumbnailUrl' => 'https://i.pinimg.com/236x/aa/bb/cc/aabbcc11.jpg',
                        'link'         => 'https://www.pinterest.com/pin/123456789012345/',
                        'domain'       => 'pinterest.com',
                        'imageWidth'   => 1000,
                        'imageHeight'  => 1000,
                    ],
                ],
            ], 200),
            'google.serper.dev/lens' => Http::response([
                'credits'        => 1,
                'visual_matches' => [
                    [
                        'title'    => 'Related Botanical Doodle Sticker Elements',
                        'image'    => 'https://i.pinimg.com/originals/dd/ee/ff/ddeeff22.png',
                        'link'     => 'https://www.pinterest.com/pin/987654321098765/',
                        'source'   => 'Pinterest',
                    ],
                ],
            ], 200),
            'i.pinimg.com/*' => Http::response($pngBytes, 200, ['Content-Type' => 'image/png']),
        ]);

        $pythonMock = Mockery::mock(VisualStylePythonClient::class);
        $pythonMock->shouldReceive('analyzeImageBase64')->once()->andReturn([
            'sha256'  => hash('sha256', $pngBytes),
            'phash'   => 'abcd1234ef567890',
            'dhash'   => '098765fe4321dcba',
            'palette' => [['hex' => '#FADCE6', 'lab' => [90.1, 10.2, -1.5], 'ratio' => 0.8]],
        ]);
        $this->app->instance(VisualStylePythonClient::class, $pythonMock);

        // Nếu có bất kỳ cuộc gọi LLM giải mã nào chạy khi import hàng loạt -> fail test ngay (đảm bảo 0đ LLM)
        $analyzerSpy = Mockery::mock(VisualStyleAnalyzerService::class);
        $analyzerSpy->shouldNotReceive('analyzeReferenceV2');
        $analyzerSpy->shouldNotReceive('analyzeMediaV2');
        $this->app->instance(VisualStyleAnalyzerService::class, $analyzerSpy);

        /** @var VisualIngredientDiscoveryService $discovery */
        $discovery = app(VisualIngredientDiscoveryService::class);

        // 1. Tìm theo chủ đề tiếng Việt
        $topicRes = $discovery->searchByTopic('hoa lá dễ thương', 'decoration_motif', 'pinterest.com', 12);
        $this->assertSame('topic_search', $topicRes['mode']);
        $this->assertCount(1, $topicRes['items']);
        $this->assertFalse($topicRes['items'][0]['already_saved']);
        $this->assertSame('pinterest:123456789012345', $topicRes['items'][0]['external_source_id']);

        // 2. Tải lưu chọn lọc (kèm 1 item trùng + 1 item SSRF nội bộ bị chặn an toàn)
        $importRes = $discovery->importSelectedImages([
            $topicRes['items'][0],
            $topicRes['items'][0], // trùng ngay trong cùng lô -> phải bị skip
            [
                'title'     => 'SSRF Attempt',
                'image_url' => 'http://127.0.0.1:8010/internal-secret.png',
            ],
        ], 'decoration_motif');

        $this->assertSame(1, $importRes['imported_count']);
        $this->assertSame(1, $importRes['skipped_duplicate_count']);
        $this->assertSame(1, $importRes['failed_count']);

        /** @var VisualReference $savedIngredient */
        $savedIngredient = $importRes['imported'][0];
        $this->assertSame(VisualIngredientCategory::DecorationMotif->value, $savedIngredient->ingredient_category);
        $this->assertSame(VisualReferenceSource::Pinterest->value, $savedIngredient->source_type);
        $this->assertSame('pinterest:123456789012345', $savedIngredient->external_source_id);
        $this->assertFalse($savedIngredient->allow_image_gen_ref);
        $this->assertSame('abcd1234ef567890', $savedIngredient->phash);

        // 3. Tìm lại cùng chủ đề -> kết quả đã tự gắn cờ `already_saved = true`
        $topicResAfter = $discovery->searchByTopic('hoa lá dễ thương', 'decoration_motif', 'pinterest.com', 12);
        $this->assertTrue($topicResAfter['items'][0]['already_saved']);
        $this->assertSame($savedIngredient->id, $topicResAfter['items'][0]['existing_reference_id']);

        // 4. Bấm "✨ Tìm ảnh tương tự" trên Pin đã lưu -> tự lấy ảnh gốc i.pinimg.com gọi Google Lens `/lens`
        $similarRes = $discovery->findSimilarFromReference($savedIngredient, 'pastel floral doodle', 10);
        $this->assertSame('visual_lens', $similarRes['mode']);
        $this->assertSame('https://i.pinimg.com/originals/aa/bb/cc/aabbcc11.png', $similarRes['lens_image_url']);
        $this->assertCount(1, $similarRes['items']);
        $this->assertSame('pinterest:987654321098765', $similarRes['items'][0]['external_source_id']);

        Http::assertSent(static function (HttpClientRequest $req): bool {
            return str_contains($req->url(), 'google.serper.dev/lens')
                && ($req['url'] ?? null) === 'https://i.pinimg.com/originals/aa/bb/cc/aabbcc11.png';
        });
    }

    /**
     * CHỨC NĂNG: Mọi cách viết địa chỉ nội bộ đều bị chặn trước khi gửi request; URL công khai vẫn hợp lệ.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không (HTTP bị chặn hoàn toàn).
     */
    public function test_import_rejects_every_spelling_of_internal_address(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $downloader = app(VisualIngredientImageDownloader::class);

        foreach ([
            'http://localhost/a.png', 'http://localhost./a.png', 'http://[::1]:8001/a.png', 'http://[::ffff:127.0.0.1]/a.png',
            'http://2130706433/a.png', 'http://0x7f.1/a.png', 'http://127.1/a.png', 'http://192.168.1.5/a.png',
            'http://169.254.169.254/latest', 'http://db.internal/a.png', 'ftp://example.com/a.png',
        ] as $url) {
            try {
                $downloader->assertSafeUrl($url);
                $this->fail("Phải chặn {$url}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('https://i.pinimg.com/a.png', $downloader->assertSafeUrl(' https://i.pinimg.com/a.png '));
        $this->assertSame('https://123rf.com/a.png', $downloader->assertSafeUrl('https://123rf.com/a.png'));
        Http::assertNothingSent();
    }

    public function test_task_2_3_pagination_hoai_co_expansion_and_empty_lens_topic_fallback(): void
    {
        config(['coreai.web_search.serper.api_key' => 'test-serper-key']);

        /** @var DesignIngredientQueryBuilder $qb */
        $qb = app(DesignIngredientQueryBuilder::class);
        $built = $qb->build('tết hoài cổ', VisualIngredientCategory::Typography, 'pinterest.com');
        $this->assertStringContainsString('retro vintage nostalgic', $built['query']);
        $this->assertStringContainsString('lunar new year festive blossom', $built['query']);

        $sanitized = $qb->sanitizeLensFallbackQuery(
            'Typography Tết Lunar New Year Projects :: Photos, videos, logos, illustrations and branding :: Behance'
        );
        $this->assertSame('Typography Tết Lunar New Year', $sanitized);

        Http::preventStrayRequests();
        Http::fake([
            'google.serper.dev/lens' => Http::response([
                'credits' => 1,
                'organic' => [],
            ], 200),
            'google.serper.dev/images' => Http::response([
                'credits' => 1,
                'images'  => [
                    [
                        'title'    => 'Vintage Tet Typography Specimen',
                        'imageUrl' => 'https://i.pinimg.com/736x/11/22/33/tet-retro.jpg',
                        'link'     => 'https://www.pinterest.com/pin/4455667788/',
                        'domain'   => 'pinterest.com',
                    ],
                ],
            ], 200),
        ]);

        /** @var VisualIngredientDiscoveryService $discovery */
        $discovery = app(VisualIngredientDiscoveryService::class);

        // 1. Phân trang page=2
        $page2 = $discovery->searchByTopic('tết hoài cổ', 'typography', 'pinterest.com', 24, null, [], 2);
        $this->assertSame(2, $page2['page']);
        $this->assertSame(24, $page2['limit']);
        $this->assertCount(1, $page2['items']);

        // 2. Khi Lens trả rỗng -> tự rơi về topic_fallback với tiêu đề đã làm sạch
        $sim = $discovery->findSimilarByImageUrl(
            imageUrl: 'https://mir-s3-cdn-cf.behance.net/projects/404/sample.png',
            queryHint: 'Typography Tết Lunar New Year Projects :: Photos, videos :: Behance',
            ingredientCategory: 'typography',
            limit: 24,
        );
        $this->assertSame('topic_fallback', $sim['mode']);
        $this->assertCount(1, $sim['items']);
        $this->assertSame('https://mir-s3-cdn-cf.behance.net/projects/404/sample.png', $sim['lens_image_url']);
    }
}
