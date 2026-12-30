<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\Contracts\CoreAiGatewayContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiImageRequest;
use Modules\CoreAi\DTOs\AiImageResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\Media\Actions\StoreGeneratedMediaAction;
use Modules\Media\DTOs\StoreGeneratedMediaDto;
use Modules\Media\Models\MediaAsset;
use Modules\Media\Tests\Concerns\UsesIsolatedMediaDisks;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationStrategy;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleEmbedding;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationGenerationService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationSelectionService;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Test tổng hợp Task 3.1 — chạy nối tiếp các service THẬT
 * (lập công thức → tạo ảnh → chốt mẫu → sửa SĐT → đơn sau). Từng bước riêng
 * lẻ đã có test ở các file `VisualExploration*Test` và `CustomerVisualTaste*Test`;
 * file này chỉ bắt lỗi ở chỗ nối giữa các bước. Chỉ AI và Python là giả lập.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_selected_hybrid_survives_phone_edit_and_guides_only_matching_next_orders(): Chốt #2 và #6.
 * - test_images_come_straight_from_planned_formula_without_agent_or_client_images(): Chốt #3.
 * - test_one_loose_ingredient_is_found_by_meaning_for_every_design_type(): Chốt #1 và #4.
 * - plan(), createStyle(), createIngredient(), createImageAsset(), bindSemanticEmbedding(): tiện ích dựng dữ liệu.
 * =====================================================================
 */
class VisualStyleExplorationAndTasteLoopTest extends TestCase
{
    use RefreshDatabase;
    use UsesIsolatedMediaDisks;

    private const BRIEF = 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen';

    /** Chuẩn bị ổ đĩa media riêng, tắt vector và Python để kết quả tất định. */
    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIsolatedMediaDisks();
        config()->set('visualstyle.embedding.enabled', false);
        $this->mock(PythonEngineClientContract::class, function ($mock): void {
            $mock->shouldReceive('health')->andReturn(['status' => 'offline']);
            $mock->shouldReceive('postJson')->andThrow(new RuntimeException('Python tắt trong test'));
            $mock->shouldReceive('baseUrl')->andReturn('http://127.0.0.1:8001');
        });
    }

    /** Dọn ổ đĩa media của test. */
    protected function tearDown(): void
    {
        $this->tearDownIsolatedMediaDisks();
        parent::tearDown();
    }

    /**
     * CHỨC NĂNG: Chốt "mẫu B, họa tiết mẫu D" → sửa SĐT giữ nguyên toàn bộ DNA đã chốt → đơn sau cùng loại
     *            ưu tiên đúng công thức đó; khách khác, loại ấn phẩm khác và gu quá cũ thì không bị ảnh hưởng.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB test, đổi đồng hồ test.
     */
    public function test_selected_hybrid_survives_phone_edit_and_guides_only_matching_next_orders(): void
    {
        $this->createStyle('Trà sen truyền thống', 'print_label', 'arched_frame');
        $this->createStyle('Trà sen nhẹ nhàng', 'print_label', 'clean_border');
        $this->createStyle('Biểu tượng trà sen', 'logo', 'badge');

        // Mỗi ngăn 2 mẫu giống hệt mô tả nên ngang điểm: thứ hạng chỉ đổi khi có gu khách.
        foreach ([
            [VisualIngredientCategory::Typography, 'typography', 'font_group'],
            [VisualIngredientCategory::LayoutFrame, 'composition', 'framing'],
            [VisualIngredientCategory::BackgroundTexture, 'environment', 'backdrop_type'],
            [VisualIngredientCategory::DecorationMotif, 'decoration', 'motif_style'],
        ] as [$category, $section, $field]) {
            foreach (['kieu_mot', 'kieu_hai'] as $value) {
                $this->createIngredient($category, 'Mẫu trà sen cổ điển', self::BRIEF, [$section => [$field => "{$section}_{$value}"]]);
            }
        }

        $customerId = 701;
        $pack = $this->plan('don-1', 'print_label', $customerId);
        $slots = $pack->variants->keyBy('slot_code');
        $first = $slots['A']->dna_sources_json;
        $second = [
            'typography'  => $slots['B']->dna_sources_json['typography'],
            'composition' => $slots['B']->dna_sources_json['composition'],
            'decoration'  => $slots['D']->dna_sources_json['decoration'],
        ];
        foreach ($second as $section => $token) {
            $this->assertNotSame($first[$section], $token, "Nhóm {$section} phải khác mẫu A thì test mới có nghĩa.");
        }

        // Vòng 1 → chốt B, mượn họa tiết của D.
        $selected = $this->app->make(VisualExplorationSelectionService::class)
            ->selectVariant($pack, $slots['B'], null, ['decoration' => 'D']);
        $locked = $selected->lockedMix;
        $this->assertSame('don-1', $locked->case_id);
        $this->assertTrue($locked->locked_by_user);
        $this->assertEquals([...$slots['B']->dna_sources_json, ...$second], $locked->dna_sources_json);
        $this->assertEquals($slots['D']->mix->resolved_dna_json['decoration'], $locked->resolved_dna_json['decoration']);
        $this->assertSame(0, VisualStyleMix::query()
            ->whereIn('id', $pack->variants->pluck('visual_style_mix_id'))
            ->where('status', VisualStyleMixStatus::Superseded->value)->count(), 'Các nhánh A..D không được đè nhau.');

        // Vòng 2 → chỉ sửa SĐT: DNA giữ nguyên 100%, vẫn khóa, SĐT mới vào nội dung gửi AI.
        $edited = $this->app->make(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: 'don-1',
            briefText: 'Giữ nguyên mẫu, chỉ sửa số điện thoại thành 0911222333',
        ));
        $this->assertTrue($edited->preservedPreviousLayout);
        $this->assertTrue($edited->lockedByUser);
        $this->assertSame($locked->resolved_dna_json, $edited->resolvedDna);
        $this->assertSame($locked->resolved_dna_json, VisualStyleMix::query()->findOrFail($edited->mixId)->resolved_dna_json);
        $this->assertSame('0911222333', $edited->promptPayload['customer_brief']['phone']);
        $this->assertSame(VisualStyleMixStatus::Superseded, $locked->fresh()->status);

        // Đơn sau cùng loại: mẫu A dùng lại đúng các phần đã chốt, kể cả phần mượn từ D.
        $this->assertEquals([...$first, ...$second], $this->plan('don-2', 'print_label', $customerId)->variants[0]->dna_sources_json);

        // Khách khác và loại ấn phẩm khác: không bị kéo theo gu này.
        $this->assertEquals($first, $this->plan('don-3', 'print_label', 702)->variants[0]->dna_sources_json);
        $logo = $this->plan('don-4', 'logo', $customerId, VisualExplorationStrategy::Wide6);
        $this->assertEquals($first, $logo->variants[0]->dna_sources_json);
        $this->assertFalse($logo->variants->contains('angle_key', VisualExplorationAngle::CustomerHistory));

        // Gu quá cũ (0.15 × 0.5^(500/90) < 0.005) không còn tác dụng.
        $this->travel(500)->days();
        $this->assertEquals($first, $this->plan('don-5', 'print_label', $customerId)->variants[0]->dna_sources_json);
    }

    /**
     * CHỨC NĂNG: Lập công thức không gọi AI tạo ảnh; tạo ảnh gửi đúng prompt đã lập, không gọi Agent
     *            và không đính ảnh chưa được phép dùng (Pinterest, mẫu khách cũ).
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB và ổ đĩa media của test.
     */
    public function test_images_come_straight_from_planned_formula_without_agent_or_client_images(): void
    {
        config()->set('queue.default', 'sync');
        /** @var list<AiImageRequest> $requests */
        $requests = [];
        // Mock không khai báo hàm nào: gọi bất kỳ hàm nào của Agent cũng ném lỗi và làm phương án thất bại.
        $this->mock(AgentStudioRunner::class);
        $this->mock(CoreAiEmbeddingContract::class);
        $this->mock(CoreAiGatewayContract::class, function ($mock) use (&$requests): void {
            $mock->shouldReceive('generateImage')->andReturnUsing(function (AiImageRequest $request) use (&$requests): AiImageResponse {
                $requests[] = $request;

                return new AiImageResponse(images: [['mime' => 'image/png', 'data' => $this->pngBinary(count($requests))]]);
            });
            $mock->shouldReceive('lastRun')->andReturn((object) ['id' => 'run-loop']);
        });

        $this->createStyle('Trà sen truyền thống', 'print_label', 'arched_frame');
        $this->createStyle('Trà sen nhẹ nhàng', 'print_label', 'clean_border');
        $pinterest = $this->createIngredient(
            VisualIngredientCategory::Typography,
            'Mẫu trà sen cổ điển',
            self::BRIEF,
            ['typography' => ['font_group' => 'calligraphy_brush']],
            ['source_type' => 'pinterest', 'media_asset_id' => $this->createImageAsset()->id],
        );

        $pack = $this->plan('anh-1', 'print_label');
        $this->assertSame([], $requests, 'Lập công thức phải là 0đ.');
        $this->assertContains("ref:{$pinterest->id}", $pack->variants->pluck('dna_sources_json.typography')->all());

        $this->app->make(VisualExplorationGenerationService::class)->requestGeneration($pack);

        $this->assertSame(VisualExplorationPackStatus::Ready, $pack->fresh()->status);
        $this->assertSame(
            $pack->variants->pluck('compiled_prompt_text')->all(),
            array_map(static fn (AiImageRequest $request): string => $request->prompt, $requests),
        );
        foreach ($requests as $request) {
            $this->assertSame([], $request->referenceImages);
        }
    }

    /**
     * CHỨC NĂNG: 1 mẫu chữ rời mô tả bằng tiếng Anh được tìm ra bằng nghĩa cho tem, bao bì và logo
     *            từ brief tiếng Việt không trùng từ nào, và nhóm chữ của nó vào đúng công thức.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi DB test.
     */
    public function test_one_loose_ingredient_is_found_by_meaning_for_every_design_type(): void
    {
        $this->bindSemanticEmbedding();
        $brush = $this->createIngredient(
            VisualIngredientCategory::Typography,
            'Vintage retro brush calligraphy',
            'Soft nostalgic lettering',
            ['typography' => ['font_group' => 'brush_script']],
        );
        $blocky = $this->createIngredient(
            VisualIngredientCategory::Typography,
            'Industrial steel stencil',
            'Hard mechanical lettering',
            ['typography' => ['font_group' => 'stencil']],
        );
        $embedding = $this->app->make(VisualStyleEmbeddingService::class);
        foreach ([$brush, $blocky] as $reference) {
            $embedding->syncReference($reference->fresh(['latestAnalysis', 'styleLinks.style']));
        }
        $this->assertSame(2, VisualStyleEmbedding::query()
            ->where('entity_type', VisualStyleEmbedding::TYPE_REFERENCE_DNA)->whereNull('design_type')->count());

        foreach (['print_label', 'packaging_menu', 'logo'] as $designType) {
            $pack = $this->plan("nghia-{$designType}", $designType, brief: 'ấm áp, hoài niệm, mềm mại cho hộp quà Tết');

            $this->assertSame($designType, $pack->design_type);
            $this->assertSame("ref:{$brush->id}", $pack->variants[0]->dna_sources_json['typography'] ?? null, $designType);
            $this->assertSame('brush_script', $pack->variants[0]->mix->resolved_dna_json['typography']['font_group'] ?? null, $designType);
        }
    }

    /** Lập 1 bộ phương án qua service thật. */
    private function plan(
        string $caseId,
        string $designType,
        ?int $customerId = null,
        VisualExplorationStrategy $strategy = VisualExplorationStrategy::Balanced4,
        string $brief = self::BRIEF,
    ): VisualExplorationPack {
        return $this->app->make(VisualExplorationPackService::class)->planPack(new VisualExplorationPackRequestDto(
            caseId: $caseId,
            briefText: $brief,
            designType: $designType,
            strategy: $strategy,
            brief: ['phone' => '0909123456'],
            customerId: $customerId,
        ));
    }

    /** Tạo 1 Style đang hoạt động, mô tả khớp brief mẫu. */
    private function createStyle(string $name, string $designType, string $framing): VisualStyle
    {
        return VisualStyle::query()->create([
            'name'                  => $name,
            'description'           => self::BRIEF,
            'schema_version'        => '2.0',
            'design_type'           => $designType,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
            'active_version_number' => 1,
            'dna_json'              => ['composition' => ['framing' => $framing]],
        ]);
    }

    /**
     * Tạo 1 chất liệu rời đã giải mã, mặc định không được phép gửi ảnh cho AI.
     *
     * @param  array<string, mixed>  $dna
     * @param  array<string, mixed>  $overrides
     */
    private function createIngredient(
        VisualIngredientCategory $category,
        string $title,
        string $description,
        array $dna,
        array $overrides = [],
    ): VisualReference {
        $reference = VisualReference::query()->create([
            'title'               => $title,
            'ingredient_category' => $category->value,
            'search_description'  => $description,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => false,
            'revision'            => 1,
            'status'              => VisualReference::STATUS_READY,
            ...$overrides,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id'    => $reference->id,
            'reference_revision'     => 1,
            'schema_version'         => '2.0',
            'raw_dna_json'           => $dna,
            'normalized_traits_json' => $dna,
            'is_stale'               => false,
        ]);

        return $reference;
    }

    /** Lưu 1 ảnh PNG thật vào Media để chắc chắn ảnh "có sẵn mà vẫn không được gửi". */
    private function createImageAsset(): MediaAsset
    {
        return $this->app->make(StoreGeneratedMediaAction::class)->executeContent($this->pngBinary(200), new StoreGeneratedMediaDto(
            tmpPath: '',
            kind: MediaAsset::KIND_IMAGE,
            title: 'Ảnh Pinterest',
            folder: 'visual-refs',
            visibility: MediaAsset::VISIBILITY_PUBLIC,
            mime: 'image/png',
            dedupe: false,
        ));
    }

    /** Tạo ảnh PNG nhỏ, khác nhau theo `$shade`. */
    private function pngBinary(int $shade): string
    {
        $image = imagecreatetruecolor(16, 12);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $shade % 256, 80, 160));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** Giả lập embedding: "hoài niệm" và "nostalgic" cùng hướng, mẫu cơ khí khác hướng, còn lại trung tính. */
    private function bindSemanticEmbedding(): void
    {
        config()->set('visualstyle.embedding.enabled', true);
        $this->mock(CoreAiEmbeddingContract::class, function ($mock): void {
            $mock->shouldReceive('embed')->andReturnUsing(static function (AiEmbeddingRequest $request): AiEmbeddingResponse {
                $text = mb_strtolower((string) ($request->texts[0] ?? ''), 'UTF-8');
                $vector = match (true) {
                    str_contains($text, 'hoài niệm'), str_contains($text, 'nostalgic') => [1.0, 0.0, 0.0],
                    str_contains($text, 'mechanical')                                 => [0.0, 1.0, 0.0],
                    default                                                           => [0.0, 0.0, 1.0],
                };

                return new AiEmbeddingResponse(
                    vectors: [$vector],
                    dimensions: 3,
                    usage: new AiUsageDto(inputUnits: 1),
                    providerKey: 'fake',
                    modelId: 'semantic-loop-test',
                    latencyMs: 1,
                );
            });
        });
    }
}
