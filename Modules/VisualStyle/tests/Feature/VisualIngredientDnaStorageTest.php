<?php

namespace Modules\VisualStyle\Tests\Feature;

use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\DTOs\AgentRunResultDto;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\CoreAi\Contracts\CoreAiEmbeddingContract;
use Modules\CoreAi\DTOs\AiEmbeddingRequest;
use Modules\CoreAi\DTOs\AiEmbeddingResponse;
use Modules\CoreAi\DTOs\AiUsageDto;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\Media\Models\MediaAsset;
use Modules\VisualStyle\Ai\Presets\VisualIngredientAnalyzerPreset;
use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Http\Resources\VisualReferenceResource;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Services\Dna\VisualDnaVisionRunner;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaAnalyzerService;
use Modules\VisualStyle\Services\Dna\VisualStyleV2AnalyzerService;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử lưu DNA riêng của chất liệu (`ingredient_dna_json`,
 * `ingredient_category`), rẽ nhánh Agent theo ngăn, bảo vệ dữ liệu cũ khi AI
 * trả `fields` rỗng và cờ `needs_reanalysis` trên `VisualReferenceResource`.
 * =====================================================================
 */
class VisualIngredientDnaStorageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Ngăn `typography` gọi Agent `visual_style.ingredient_analyzer`,
     *            lưu `ingredient_dna_json.fields`, ánh xạ `pictorial_elements` &
     *            `letter_effects` sang `raw_dna_json.typography`, đặt `design_type = null`
     *            và `section_states.environment = not_applicable`.
     */
    public function test_typography_calls_ingredient_analyzer_and_stores_ingredient_dna_with_canonical_bridge(): void
    {
        $calledAgents = [];
        $this->bindFakePipeline(
            dnaPayload: $this->sampleTypographyIngredientPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.65, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#C62828', 'ratio' => 0.35, 'lab' => [44.0, 62.0, 40.0]],
            ],
            onVisionRun: static function (AgentRunInputDto $input) use (&$calledAgents): void {
                $calledAgents[] = (string) $input->agentCodeOrId;
            },
        );

        $reference = $this->makeReference(VisualIngredientCategory::Typography->value);

        $analysis = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $reference,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );

        $this->assertSame([VisualIngredientAnalyzerPreset::CODE], $calledAgents);
        $this->assertSame(VisualIngredientCategory::Typography->value, $analysis->ingredient_category);
        $this->assertIsArray($analysis->ingredient_dna_json);
        $this->assertSame('custom_lettering', $analysis->ingredient_dna_json['fields']['font_group'] ?? null);
        $this->assertSame(
            ['mái cổng cong ở trên cùng, do nét ngang dòng đầu kéo dài'],
            $analysis->ingredient_dna_json['fields']['pictorial_elements'] ?? null,
        );
        $this->assertSame(['glow', 'drop_shadow'], $analysis->ingredient_dna_json['fields']['effect_types'] ?? null);

        $this->assertSame(
            ['mái cổng cong ở trên cùng, do nét ngang dòng đầu kéo dài'],
            $analysis->raw_dna_json['typography']['pictorial_elements'] ?? null,
        );
        $letterEffects = $analysis->raw_dna_json['typography']['letter_effects'] ?? [];
        $this->assertIsArray($letterEffects);
        $this->assertContains('Tỏa sáng quanh chữ', $letterEffects);
        $this->assertContains('Đổ bóng', $letterEffects);

        $this->assertArrayHasKey('design_type', $analysis->raw_dna_json);
        $this->assertNull($analysis->raw_dna_json['design_type']);
        $this->assertSame('not_applicable', $analysis->section_states_json['environment'] ?? null);
        $this->assertSame('not_applicable', $analysis->raw_dna_json['section_states']['environment'] ?? null);
        $this->assertSame('applicable', $analysis->section_states_json['color_mood'] ?? null);
    }

    /**
     * CHỨC NĂNG: Ngăn `decoration_motif` và `full_design` chạy Agent `visual_style.dna_analyzer`,
     *            để `ingredient_dna_json` null; `design_type` null với `decoration_motif` và giữ
     *            `print_label` với `full_design`.
     */
    public function test_decoration_motif_and_full_design_use_legacy_analyzer_and_null_ingredient_dna(): void
    {
        $calledAgents = [];
        $this->bindFakePipeline(
            dnaPayload: $this->sampleLegacyDnaPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.60, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#2E4057', 'ratio' => 0.40, 'lab' => [27.0, 2.0, -16.0]],
            ],
            onVisionRun: static function (AgentRunInputDto $input) use (&$calledAgents): void {
                $calledAgents[] = (string) $input->agentCodeOrId;
            },
        );

        $motifRef = $this->makeReference(VisualIngredientCategory::DecorationMotif->value);
        $fullRef = $this->makeReference(VisualIngredientCategory::FullDesign->value);

        $analyzer = app(VisualStyleV2AnalyzerService::class);
        $motifAnalysis = $analyzer->analyzeReferenceV2(
            reference: $motifRef,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );
        $fullAnalysis = $analyzer->analyzeReferenceV2(
            reference: $fullRef,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );

        $this->assertSame([
            VisualStyleDnaAnalyzerPreset::CODE,
            VisualStyleDnaAnalyzerPreset::CODE,
        ], $calledAgents);

        $this->assertSame(VisualIngredientCategory::DecorationMotif->value, $motifAnalysis->ingredient_category);
        $this->assertNull($motifAnalysis->ingredient_dna_json);
        $this->assertNull($motifAnalysis->raw_dna_json['design_type'] ?? null);

        $this->assertSame(VisualIngredientCategory::FullDesign->value, $fullAnalysis->ingredient_category);
        $this->assertNull($fullAnalysis->ingredient_dna_json);
        $this->assertSame(VisualDesignType::PrintLabel->value, $fullAnalysis->raw_dna_json['design_type'] ?? null);
    }

    /**
     * CHỨC NĂNG: Khi đã có kết quả cũ mà lần giải mã sau AI trả `fields` toàn null thì
     *            ném `AiGatewayException`, bản ghi cũ vẫn `is_stale = false` và mô tả không đổi.
     */
    public function test_empty_ingredient_fields_throws_without_staling_previous_analysis_or_changing_description(): void
    {
        $reference = $this->makeReference(
            VisualIngredientCategory::Typography->value,
            'Mô tả kiểu chữ vẽ tay cũ cần giữ nguyên',
        );

        $this->bindFakePipeline(
            dnaPayload: $this->sampleTypographyIngredientPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.65, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#C62828', 'ratio' => 0.35, 'lab' => [44.0, 62.0, 40.0]],
            ],
        );

        $previousAnalysis = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $reference,
            attachment: $this->onePixelPngAttachment(),
        );
        $this->assertFalse($previousAnalysis->is_stale);

        $this->bindFakePipeline(
            dnaPayload: [
                'fields' => [
                    'font_group'         => null,
                    'pictorial_elements' => null,
                    'effect_types'       => null,
                    'weight'             => null,
                ],
                'style_summary'      => 'Mô tả mới không được phép ghi đè',
                'style_constraints'  => '',
                'tag_suggestions'    => [],
                'confidence'         => 0.2,
                'content_exclusions' => [
                    'brand_names'           => [],
                    'product_names'         => [],
                    'contact_info'          => [],
                    'characters_or_mascots' => [],
                    'sample_text'           => [],
                ],
            ],
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.65, 'lab' => [91.5, 2.5, 11.2]],
            ],
        );

        $thrown = null;
        try {
            app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
                reference: $reference->fresh(),
                attachment: $this->onePixelPngAttachment(),
            );
        } catch (AiGatewayException $e) {
            $thrown = $e;
        }

        $this->assertInstanceOf(AiGatewayException::class, $thrown);
        $this->assertFalse((bool) $previousAnalysis->fresh()->is_stale);
        $this->assertSame(
            1,
            VisualReferenceAnalysis::query()->where('visual_reference_id', $reference->id)->count(),
        );
        $this->assertSame('Mô tả kiểu chữ vẽ tay cũ cần giữ nguyên', $reference->fresh()->search_description);
    }

    /**
     * CHỨC NĂNG: `VisualReferenceResource` trả `needs_reanalysis = true` khi đổi ngăn
     *            `typography` sang `decoration_motif`, trả `false` với bản cũ có `ingredient_category = null`,
     *            và xuất `ingredient_category`, `ingredient_dna` trong `latest_analysis`.
     */
    public function test_resource_reports_needs_reanalysis_on_category_change_and_keeps_legacy_null_category_valid(): void
    {
        $typographyRef = $this->makeReference(VisualIngredientCategory::Typography->value);
        $storedIngredientDna = [
            'schema_version' => '1.0',
            'category'       => VisualIngredientCategory::Typography->value,
            'fields'         => ['font_group' => 'custom_lettering'],
        ];

        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $typographyRef->id,
            'reference_revision'  => (int) $typographyRef->revision,
            'schema_version'      => '2.0',
            'ingredient_category' => VisualIngredientCategory::Typography->value,
            'ingredient_dna_json' => $storedIngredientDna,
            'raw_dna_json'        => [],
            'section_states_json' => [],
            'is_stale'            => false,
        ]);

        $typographyRef->update(['ingredient_category' => VisualIngredientCategory::DecorationMotif->value]);
        $reloadedChanged = VisualReference::query()
            ->with('latestAnalysis')
            ->withExists('analyses')
            ->findOrFail($typographyRef->id);

        $changedData = VisualReferenceResource::make($reloadedChanged)->resolve();
        $this->assertTrue($changedData['needs_reanalysis']);
        $this->assertSame(VisualIngredientCategory::Typography->value, $changedData['latest_analysis']['ingredient_category'] ?? null);
        $this->assertSame($storedIngredientDna, $changedData['latest_analysis']['ingredient_dna'] ?? null);
        $this->assertSame('general', $changedData['latest_analysis']['dna_view']['source'] ?? null);

        $typographyRef->update(['ingredient_category' => VisualIngredientCategory::Typography->value]);
        $restoredView = VisualReferenceResource::make($typographyRef->fresh('latestAnalysis'))->resolve()['latest_analysis']['dna_view'];
        $this->assertSame('ingredient', $restoredView['source']);
        $this->assertSame(['Chữ vẽ / cách điệu riêng'], $restoredView['groups'][0]['items'][0]['values']);

        $legacyRef = $this->makeReference(VisualIngredientCategory::Typography->value);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $legacyRef->id,
            'reference_revision'  => (int) $legacyRef->revision,
            'schema_version'      => '2.0',
            'ingredient_category' => null,
            'ingredient_dna_json' => null,
            'raw_dna_json'        => [],
            'section_states_json' => [],
            'is_stale'            => false,
        ]);

        $reloadedLegacy = VisualReference::query()
            ->with('latestAnalysis')
            ->withExists('analyses')
            ->findOrFail($legacyRef->id);

        $legacyData = VisualReferenceResource::make($reloadedLegacy)->resolve();
        $this->assertFalse($legacyData['needs_reanalysis']);
        $this->assertNull($legacyData['latest_analysis']['ingredient_category'] ?? null);
        $this->assertNull($legacyData['latest_analysis']['ingredient_dna'] ?? null);
        $this->assertTrue($legacyData['latest_analysis']['dna_view']['upgrade_available']);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm "chữ có mái cổng, tỏa sáng" phải ra đúng mẫu chữ có hình
     *            ẩn và hiệu ứng đó, đứng trên mẫu chữ thường.
     * =====================================================================
     */
    public function test_brief_mentioning_hidden_shape_and_effect_finds_matching_lettering_first(): void
    {
        $palette = [['hex' => '#F5E6D3', 'ratio' => 1.0, 'lab' => [91.5, 2.5, 11.2]]];
        $plainPayload = array_merge($this->sampleTypographyIngredientPayload(), [
            'fields'          => ['font_group' => 'clean_sans', 'weight' => 'regular'],
            'style_summary'   => 'Kiểu không chân gọn gàng, nét đều.',
            'tag_suggestions' => ['không chân'],
        ]);

        $match = $this->makeReference(VisualIngredientCategory::Typography->value);
        $this->bindFakePipeline(dnaPayload: $this->sampleTypographyIngredientPayload(), palette: $palette);
        app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2($match, $this->onePixelPngAttachment());

        $plain = $this->makeReference(VisualIngredientCategory::Typography->value);
        $this->bindFakePipeline(dnaPayload: $plainPayload, palette: $palette);
        app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2($plain, $this->onePixelPngAttachment());

        $description = (string) $match->fresh()->search_description;
        $this->assertStringContainsString('mái cổng cong', $description);
        $this->assertStringContainsString('Tỏa sáng quanh chữ', $description);

        $candidates = app(VisualIngredientMatcherService::class)
            ->matchCandidatesBySection('chữ có mái cổng, tỏa sáng')['typography'];

        $this->assertSame($match->id, $candidates[0]['reference_id'] ?? null);
        $this->assertNotSame([], $candidates[0]['matched_keywords']);
    }

    /** CHỨC NĂNG: Tạo bản ghi `VisualReference` thử nghiệm cho ngăn chỉ định. */
    private function makeReference(string $ingredientCategory, ?string $searchDescription = null): VisualReference
    {
        $asset = MediaAsset::query()->create([
            'kind'            => MediaAsset::KIND_IMAGE,
            'visibility'      => MediaAsset::VISIBILITY_PUBLIC,
            'folder'          => 'visual-styles',
            'title'           => 'Test Ingredient ' . uniqid(),
            'checksum_sha256' => hash('sha256', uniqid('asset', true)),
        ]);

        return VisualReference::query()->create([
            'media_asset_id'      => $asset->id,
            'title'               => 'Mẫu chất liệu thử nghiệm',
            'ingredient_category' => $ingredientCategory,
            'search_description'  => $searchDescription,
            'source_type'         => VisualReferenceSource::Upload->value,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_PENDING,
        ])->refresh();
    }

    /**
     * CHỨC NĂNG: Trả ảnh PNG 1x1 mẫu dạng attachment base64.
     *
     * @return array{mime: string, data: string}
     */
    private function onePixelPngAttachment(): array
    {
        return [
            'mime' => 'image/png',
            'data' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO7Z0ioAAAAASUVORK5CYII=',
        ];
    }

    /**
     * CHỨC NĂNG: Trả payload DNA riêng mẫu cho ngăn `typography`.
     *
     * @return array<string, mixed>
     */
    private function sampleTypographyIngredientPayload(): array
    {
        return [
            'fields' => [
                'font_group'            => 'custom_lettering',
                'pictorial_elements'    => ['mái cổng cong ở trên cùng, do nét ngang dòng đầu kéo dài'],
                'effect_types'          => ['glow', 'drop_shadow'],
                'effect_intensity'      => 'medium',
                'effect_color_relation' => 'lighter_than_text',
                'weight'                => 'bold',
                'path_style'            => 'arc_up',
            ],
            'style_summary'      => 'Chữ vẽ tay uốn vòm có hình mái cổng và quầng sáng mềm.',
            'style_constraints'  => 'Giữ nét chữ dày và quầng sáng nhẹ quanh nét.',
            'tag_suggestions'    => ['chữ vẽ tay', 'mái cổng', 'tỏa sáng'],
            'confidence'         => 0.91,
            'content_exclusions' => [
                'brand_names'           => [],
                'product_names'         => [],
                'contact_info'          => [],
                'characters_or_mascots' => [],
                'sample_text'           => ['Xuân An Khang'],
            ],
        ];
    }

    /**
     * CHỨC NĂNG: Trả payload 8 DNA V2 mẫu cho nhánh giải mã cũ.
     *
     * @return array<string, mixed>
     */
    private function sampleLegacyDnaPayload(): array
    {
        return [
            'composition' => [
                'layout_mode'    => 'centered',
                'framing_rule'   => 'centered',
                'negative_space' => 'balanced',
            ],
            'camera' => [
                'render_mode'     => 'flat_2d',
                'surface_texture' => 'paper',
            ],
            'lighting' => [
                'lighting_mode' => 'flat',
            ],
            'environment' => [
                'background_type' => 'solid',
                'backdrop'        => 'Nền kem phẳng',
            ],
            'color_mood' => [
                'palette_hex' => ['#F5E6D3', '#2E4057'],
                'temperature' => 'warm',
                'mood_group'  => 'craft',
            ],
            'typography' => [
                'font_group' => 'clean_sans',
                'weight'     => 'regular',
            ],
            'illustration' => [
                'technique'   => 'vector_flat',
                'stylization' => 'minimal_stylized',
            ],
            'decoration' => [
                'disable_all'     => false,
                'density'         => 'sparse',
                'placement'       => 'corners',
                'motif_groups'    => ['hoa văn góc mảnh'],
                'excluded_motifs' => [],
            ],
            'section_states' => [
                'composition'  => 'applicable',
                'camera'       => 'applicable',
                'lighting'     => 'applicable',
                'environment'  => 'applicable',
                'color_mood'   => 'applicable',
                'typography'   => 'not_applicable',
                'illustration' => 'applicable',
                'decoration'   => 'applicable',
            ],
            'subject_rules' => [
                'preserve'  => ['Giữ họa tiết mảnh đều'],
                'forbidden' => [],
            ],
            'content_exclusions' => [
                'brand_names'           => [],
                'product_names'         => [],
                'contact_info'          => [],
                'characters_or_mascots' => [],
                'sample_text'           => [],
            ],
            'style_constraints'    => 'Giữ bố cục thoáng và họa tiết góc tinh gọn.',
            'style_summary'        => 'Họa tiết vector phẳng nhẹ nhàng trên nền kem.',
            'confidence'           => 0.88,
            'category_suggestions' => [],
            'tag_suggestions'      => ['họa tiết góc', 'vector phẳng'],
        ];
    }

    /**
     * CHỨC NĂNG: Giả lập `PythonEngineClientContract`, `CoreAiEmbeddingContract` và `AgentStudioRunner`.
     *
     * @param  array<string, mixed>  $dnaPayload
     * @param  list<array<string, mixed>>  $palette
     * @param  (Closure(AgentRunInputDto): void)|null  $onVisionRun
     */
    private function bindFakePipeline(array $dnaPayload, array $palette, ?Closure $onVisionRun = null): void
    {
        $this->app->instance(PythonEngineClientContract::class, new class($palette) implements PythonEngineClientContract
        {
            /** @param list<array<string, mixed>> $palette */
            public function __construct(private readonly array $palette) {}

            public function health(): array
            {
                return ['status' => 'ok'];
            }

            public function postJson(string $uri, array $payload = [], ?int $timeoutSeconds = null): array
            {
                if (str_contains($uri, 'similarity')) {
                    throw new RuntimeException('Python similarity offline in test');
                }
                if ($uri === '/api/visual-styles/analyze-image') {
                    return [
                        'sha256'  => hash('sha256', (string) ($payload['image_base64'] ?? 'sample')),
                        'phash'   => 'a1b2c3d4e5f60718',
                        'dhash'   => '1807f6e5d4c3b2a1',
                        'palette' => $this->palette,
                    ];
                }

                return ['matches' => []];
            }

            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }
        });

        $this->app->instance(CoreAiEmbeddingContract::class, new class implements CoreAiEmbeddingContract
        {
            public function embed(AiEmbeddingRequest $request): AiEmbeddingResponse
            {
                $vectors = array_map(static fn () => array_fill(0, 16, 0.25), $request->inputs);

                return new AiEmbeddingResponse(
                    embeddings: $vectors,
                    dimensions: 16,
                    remoteModelId: 'text-embedding-test',
                    providerKey: 'gemini-test',
                    usage: new AiUsageDto(inputTokens: 32, outputTokens: 0, totalTokens: 32),
                );
            }

            public function lastRun(): ?object
            {
                return null;
            }
        });

        $this->app->instance(AgentStudioRunner::class, new class($dnaPayload, $onVisionRun) extends AgentStudioRunner
        {
            /**
             * @param  array<string, mixed>  $payload
             * @param  (Closure(AgentRunInputDto): void)|null  $callback
             */
            public function __construct(
                private readonly array $payload,
                private readonly ?Closure $callback = null,
            ) {}

            public function runSync(AgentRunInputDto $input): AgentRunResultDto
            {
                if ($this->callback !== null) {
                    ($this->callback)($input);
                }

                return new AgentRunResultDto(
                    executionId: 'exec-ingredient-' . uniqid(),
                    agentId: 1,
                    agentCode: (string) $input->agentCodeOrId,
                    conversationId: null,
                    text: json_encode($this->payload, JSON_UNESCAPED_UNICODE) ?: '{}',
                    structuredData: $this->payload,
                    toolTraces: [],
                    aiRunId: null,
                    usage: ['input_tokens' => 110, 'output_tokens' => 95, 'total_tokens' => 205],
                );
            }
        });

        $this->app->forgetInstance(VisualStylePythonClient::class);
        $this->app->forgetInstance(VisualStyleEmbeddingService::class);
        $this->app->forgetInstance(VisualDnaVisionRunner::class);
        $this->app->forgetInstance(VisualIngredientDnaAnalyzerService::class);
        $this->app->forgetInstance(VisualStyleV2AnalyzerService::class);
    }
}
