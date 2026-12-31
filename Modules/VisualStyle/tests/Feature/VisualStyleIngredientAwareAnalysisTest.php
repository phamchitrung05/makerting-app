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
use Modules\Media\Models\MediaAsset;
use Modules\Taxonomy\Models\Tag;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Services\Dna\VisualStyleV2AnalyzerService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử giải mã 8 DNA V2 nhận thức theo ngăn chất liệu
 * (`ingredient_category`) và gán đúng vai trò màu nền / màu chữ từ dải viền
 * ảnh thật thay vì chỉ đoán theo tỷ lệ diện tích.
 * =====================================================================
 */
class VisualStyleIngredientAwareAnalysisTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Ngăn `typography` gọi kèm `designType: print_label` phải bỏ `design_type`,
     *            `available_tags` (không lộ thẻ "Tem nhãn thực phẩm") và gửi `ingredient_category = typography`.
     */
    public function test_typography_ingredient_omits_design_type_and_available_tags_and_sends_ingredient_focus(): void
    {
        Tag::query()->create([
            'scope'  => 'visual_style',
            'name'   => 'Tem nhãn thực phẩm',
            'status' => 'active',
        ]);

        $capturedPrompt = '';
        $this->bindFakePipeline(
            dnaPayload: $this->sampleDnaPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.65, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#8B5E3C', 'ratio' => 0.35, 'lab' => [44.1, 16.2, 23.8]],
            ],
            onVisionRun: static function (AgentRunInputDto $input) use (&$capturedPrompt): void {
                $capturedPrompt = $input->prompt;
            },
        );

        $reference = $this->makeReference(VisualIngredientCategory::Typography->value);

        app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $reference,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );

        $escapedTagName = trim((string) json_encode('Tem nhãn thực phẩm'), '"');

        $this->assertNotSame('', $capturedPrompt);
        $this->assertStringNotContainsString('print_label', $capturedPrompt);
        $this->assertStringNotContainsString('available_tags', $capturedPrompt);
        $this->assertStringNotContainsString('available_categories', $capturedPrompt);
        $this->assertStringNotContainsString('Tem nhãn thực phẩm', $capturedPrompt);
        $this->assertStringNotContainsString($escapedTagName, $capturedPrompt);
        $this->assertStringContainsString('"ingredient_category"', $capturedPrompt);
        $this->assertStringContainsString('"typography"', $capturedPrompt);
        $this->assertStringContainsString('"ingredient_focus"', $capturedPrompt);
        $this->assertStringContainsString('custom_lettering', $capturedPrompt);
    }

    /**
     * CHỨC NĂNG: Ngăn `full_design` gọi kèm `print_label` vẫn giữ `design_type` và `available_tags`.
     */
    public function test_full_design_ingredient_keeps_design_type_and_available_tags_in_prompt(): void
    {
        Tag::query()->create([
            'scope'  => 'visual_style',
            'name'   => 'Tem nhãn thực phẩm',
            'status' => 'active',
        ]);

        $capturedPrompt = '';
        $this->bindFakePipeline(
            dnaPayload: $this->sampleDnaPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.65, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#8B5E3C', 'ratio' => 0.35, 'lab' => [44.1, 16.2, 23.8]],
            ],
            onVisionRun: static function (AgentRunInputDto $input) use (&$capturedPrompt): void {
                $capturedPrompt = $input->prompt;
            },
        );

        $reference = $this->makeReference(VisualIngredientCategory::FullDesign->value);

        app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $reference,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );

        $escapedTagName = trim((string) json_encode('Tem nhãn thực phẩm'), '"');

        $this->assertNotSame('', $capturedPrompt);
        $this->assertStringContainsString('design_type', $capturedPrompt);
        $this->assertStringContainsString('print_label', $capturedPrompt);
        $this->assertStringContainsString('available_tags', $capturedPrompt);
        $this->assertTrue(
            str_contains($capturedPrompt, 'Tem nhãn thực phẩm') || str_contains($capturedPrompt, $escapedTagName),
            'Prompt của full_design phải chứa thẻ có sẵn trong available_tags.',
        );
    }

    /**
     * CHỨC NĂNG: Ảnh chữ kem to trên nền đỏ (palette Python xếp kem đứng đầu) trong ngăn `typography`
     *            phải nhận `background` là đỏ và `text` là kem, không trùng vai trò.
     */
    public function test_large_cream_lettering_on_red_background_assigns_red_background_and_cream_text(): void
    {
        $img = imagecreatetruecolor(120, 80);
        try {
            $red = imagecolorallocate($img, 198, 40, 40);     // #C62828
            $cream = imagecolorallocate($img, 245, 230, 211); // #F5E6D3
            imagefilledrectangle($img, 0, 0, 119, 79, $red);
            // Khối chữ kem chiếm 60% diện tích ở giữa, dải viền ngoài hoàn toàn là màu đỏ
            imagefilledrectangle($img, 12, 10, 107, 69, $cream);

            ob_start();
            imagepng($img);
            $pngBinary = (string) ob_get_clean();
        } finally {
            imagedestroy($img);
        }

        $this->bindFakePipeline(
            dnaPayload: $this->sampleDnaPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.58, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#C62828', 'ratio' => 0.34, 'lab' => [44.0, 62.0, 40.0]],
                ['hex' => '#D4AF37', 'ratio' => 0.08, 'lab' => [73.0, 6.0, 60.0]],
            ],
        );

        $reference = $this->makeReference(VisualIngredientCategory::Typography->value);

        $analysis = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2(
            reference: $reference,
            attachment: [
                'mime' => 'image/png',
                'data' => base64_encode($pngBinary),
            ],
            designType: VisualDesignType::PrintLabel->value,
        );

        $roles = $analysis->raw_dna_json['color_mood']['color_roles'] ?? [];
        $this->assertCount(3, $roles);

        // Thứ tự phần tử giữ nguyên theo palette Python
        $this->assertSame('#F5E6D3', $roles[0]['hex']);
        $this->assertSame('#C62828', $roles[1]['hex']);
        $this->assertSame('#D4AF37', $roles[2]['hex']);

        // Vai trò được gán đúng theo dải viền (nền đỏ) và độ tương phản độ sáng (chữ kem)
        $this->assertSame('text', $roles[0]['role']);
        $this->assertSame('background', $roles[1]['role']);
        $this->assertSame('primary', $roles[2]['role']);
    }

    /** CHỨC NĂNG: Tạo bản ghi `VisualReference` ở trạng thái chờ giải mã cho ngăn chỉ định. */
    private function makeReference(string $ingredientCategory): VisualReference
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
            'source_type'         => VisualReferenceSource::Upload->value,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => true,
            'status'              => VisualReference::STATUS_PENDING,
        ]);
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
     * CHỨC NĂNG: Trả payload 8 DNA V2 mẫu không chứa sẵn `color_roles` để kiểm thử bộ gán vai trò màu.
     *
     * @return array<string, mixed>
     */
    private function sampleDnaPayload(): array
    {
        return [
            'fields' => [
                'font_group' => 'custom_lettering',
                'weight'     => 'bold',
                'path_style' => 'arc_up',
            ],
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
                'backdrop'        => 'Nền đỏ phẳng',
            ],
            'color_mood' => [
                'palette_hex' => ['#F5E6D3', '#C62828'],
                'temperature' => 'warm',
                'mood_group'  => 'festive',
            ],
            'typography' => [
                'font_group' => 'custom_lettering',
                'weight'     => 'bold',
                'path_style' => 'arc_up',
            ],
            'illustration' => [
                'technique'   => 'vector_flat',
                'stylization' => 'minimal_stylized',
            ],
            'decoration' => [
                'disable_all'     => false,
                'density'         => 'sparse',
                'placement'       => 'around_text',
                'motif_groups'    => ['ánh sao nhỏ'],
                'excluded_motifs' => [],
            ],
            'section_states' => [
                'composition'  => 'applicable',
                'camera'       => 'applicable',
                'lighting'     => 'applicable',
                'environment'  => 'applicable',
                'color_mood'   => 'applicable',
                'typography'   => 'applicable',
                'illustration' => 'not_applicable',
                'decoration'   => 'applicable',
            ],
            'subject_rules' => [
                'preserve'  => ['Giữ nét chữ uốn lượn dày dặn'],
                'forbidden' => [],
            ],
            'content_exclusions' => [
                'brand_names'           => [],
                'product_names'         => [],
                'contact_info'          => [],
                'characters_or_mascots' => [],
                'sample_text'           => ['Xuân An Khang'],
            ],
            'style_constraints'    => 'Giữ nét chữ vẽ tay dày và tương phản sáng tối rõ.',
            'style_summary'        => 'Kiểu chữ vẽ tay uốn vòm nét dày mang cảm giác lễ hội ấm áp.',
            'confidence'           => 0.92,
            'category_suggestions' => [],
            'tag_suggestions'      => ['chữ vẽ tay', 'uốn vòm', 'lễ hội'],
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
                    executionId: 'exec-v2-' . uniqid(),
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
        $this->app->forgetInstance(VisualStyleV2AnalyzerService::class);
    }
}
