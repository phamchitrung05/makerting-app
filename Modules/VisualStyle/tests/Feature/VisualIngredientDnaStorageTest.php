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
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\Dna\VisualStyleV2AnalyzerService;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingService;
use Modules\VisualStyle\Services\Embedding\VisualStyleEmbeddingTextBuilder;
use Modules\VisualStyle\Services\VisualStylePythonClient;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử lưu DNA riêng của chất liệu (`ingredient_dna_json`,
 * `ingredient_category`), rẽ nhánh Agent theo ngăn, bảo vệ dữ liệu cũ khi AI
 * trả `fields` rỗng và cờ `needs_reanalysis` trên `VisualReferenceResource`.
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_background_catalog_and_normalization(), test_background_analysis_and_search(),
 *   test_background_without_measurement(): kiểm tra nền từ danh mục đến tìm kiếm.
 * - test_typography_calls_ingredient_analyzer_and_stores_ingredient_dna_with_canonical_bridge(),
 *   test_motif_and_frame_use_ingredient_analyzer_while_full_design_keeps_general_dna(): phân nhánh giải mã.
 * - test_empty_ingredient_fields_throws_without_staling_previous_analysis_or_changing_description(),
 *   test_resource_reports_needs_reanalysis_on_category_change_and_keeps_legacy_null_category_valid(),
 *   test_brief_mentioning_hidden_shape_and_effect_finds_matching_lettering_first(): kiểm tra dữ liệu sau giải mã.
 * - makeReference(), onePixelPngAttachment(), sampleTypographyIngredientPayload(),
 *   sampleLegacyDnaPayload(), bindFakePipeline(): dựng dữ liệu giả lập.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ảnh mẫu, phản hồi AI và số đo giả lập.
 * - OUTPUT: Kết quả kiểm tra bản lưu, hiển thị và tìm kiếm.
 * =====================================================================
 */
class VisualIngredientDnaStorageTest extends TestCase
{
    use RefreshDatabase;

    private const BACKGROUND = [
        'background_type' => 'textured', 'surface_type' => 'wood', 'roughness' => 'strong',
        'embedded_pattern' => 'vân sóng dọc', 'gradient_style' => 'radial', 'text_safe_area' => 'trống ở giữa',
        'tone_level' => 'medium', 'seamless' => true, 'recolorable' => false,
    ];

    /** CHỨC NĂNG: Kiểm tra danh mục. INPUT: Trường hợp lệ và sai kiểu. OUTPUT: Schema chặt, lọc đúng trường. */
    public function test_background_catalog_and_normalization(): void
    {
        $service = app(VisualIngredientDnaSchemaService::class);
        $fields = $service->schema('background_texture')['properties']['fields'];
        $this->assertFalse($fields['additionalProperties']);
        $this->assertSame(array_keys(self::BACKGROUND), $fields['required']);
        $this->assertSame(['boolean', 'null'], $fields['properties']['recolorable']['type']);
        foreach (['wood', 'fabric', 'stone', 'metal_foil', 'kraft'] as $surface) {
            $this->assertContains($surface, $fields['properties']['surface_type']['enum']);
        }
        $normalized = $service->normalize('background_texture', ['fields' => [
            'surface_type' => 'invalid', 'tone_level' => null, 'seamless' => 'true', 'recolorable' => false,
            'gradient_style' => 'spiral', 'embedded_pattern' => '  vân nổi  ', 'text_safe_area' => [], 'font_group' => 'brush_script',
        ]]);
        $this->assertSame(['embedded_pattern' => 'vân nổi', 'recolorable' => false], $normalized['fields']);
    }

    /**
     * CHỨC NĂNG: Kiểm tra cầu nối, màu đo, mô tả, thẻ, tìm kiếm và đổi ngăn.
     * INPUT : Ảnh nền gỗ có số đo Python giả lập. OUTPUT: Bản chuẩn và dữ liệu kho chất liệu.
     */
    public function test_background_analysis_and_search(): void
    {
        $this->bindFakePipeline(
            ['fields' => self::BACKGROUND, 'tag_suggestions' => ['thớ gỗ', 'vân sóng']],
            [['hex' => '#c49a6c', 'ratio' => 1.0]],
            function (AgentRunInputDto $input): void {
                $this->assertSame(VisualIngredientAnalyzerPreset::CODE, $input->agentCodeOrId);
                $this->assertStringContainsString('KHÔNG ghi tên màu hay mã màu', json_decode($input->prompt, true)['ingredient_focus']);
                $this->assertStringNotContainsString('python_palette', $input->prompt);
            },
        );
        $reference = $this->makeReference('background_texture');
        $analysis = app(VisualStyleV2AnalyzerService::class)->analyzeReferenceV2($reference, $this->onePixelPngAttachment())->refresh();
        $this->assertSame(self::BACKGROUND, $analysis->ingredient_dna_json['fields']);
        $dna = $analysis->raw_dna_json;
        $this->assertSame(['surface_texture' => 'wood', 'texture_intensity' => 'strong'], $dna['camera']);
        $this->assertSame([
            'background_type' => 'textured', 'texture_pattern' => 'vân sóng dọc',
            'gradient_style' => 'radial', 'text_safe_area' => 'trống ở giữa',
        ], $dna['environment']);
        $this->assertSame('applicable', $analysis->section_states_json['color_mood']);
        $this->assertSame(['#C49A6C'], $dna['color_mood']['palette_hex']);
        $this->assertSame(['background' => '#C49A6C'], array_column($dna['color_mood']['color_roles'], 'hex', 'role'));
        $reference = $reference->fresh('latestAnalysis');
        $items = VisualReferenceResource::make($reference)->resolve()['latest_analysis']['dna_view']['groups'][0]['items'];
        $this->assertSame(array_keys(self::BACKGROUND), array_column($items, 'key'));
        $this->assertSame([['Trung bình'], ['Có'], ['Không']], array_slice(array_column($items, 'values'), -3));
        $this->assertContains('thớ gỗ', $reference->tags_json);
        foreach (['Gỗ', 'Rõ rệt', 'vân sóng dọc', 'Tỏa tròn', 'trống ở giữa'] as $part) {
            $this->assertStringContainsString($part, $reference->search_description);
        }
        $indexed = app(VisualStyleEmbeddingTextBuilder::class)->buildForReference($reference)->indexedText;
        foreach (['surface_texture=wood', 'texture_pattern=vân sóng dọc', 'thớ gỗ'] as $part) {
            $this->assertStringContainsString($part, $indexed);
        }
        $matches = app(VisualIngredientMatcherService::class)->matchCandidatesBySection('nền gỗ vân sóng dọc');
        $this->assertSame($reference->id, $matches['environment'][0]['reference_id'] ?? null);
        $reference->update(['ingredient_category' => 'full_design']);
        $this->assertTrue(VisualReferenceResource::make($reference->fresh('latestAnalysis'))->resolve()['needs_reanalysis']);
    }

    /** CHỨC NĂNG: Kiểm tra thiếu số đo. INPUT: Bảng rỗng hoặc mã lỗi. OUTPUT: Không tự tạo màu nền. */
    public function test_background_without_measurement(): void
    {
        foreach ([[], [['ratio' => 1.0]], [['hex' => 'invalid']]] as $palette) {
            $this->bindFakePipeline(['fields' => self::BACKGROUND], $palette);
            $result = app(VisualStyleV2AnalyzerService::class)->analyzeAttachmentV2(
                $this->onePixelPngAttachment(), ingredientCategory: 'background_texture',
            );
            $this->assertSame([], $result['dna']['color_mood']);
            $this->assertSame('not_applicable', $result['dna']['section_states']['color_mood']);
        }
    }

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
     * CHỨC NĂNG: Chọn đúng agent, lưu DNA riêng và tạo mô tả, thẻ, chỉ mục theo ngăn.
     * INPUT : Phản hồi giả lập cho ba loại ảnh. OUTPUT: Kiểm tra dữ liệu lưu và tìm kiếm.
     */
    public function test_motif_and_frame_use_ingredient_analyzer_while_full_design_keeps_general_dna(): void
    {
        $calledAgents = [];
        $this->bindFakePipeline(
            dnaPayload: [
                'fields' => [
                    'motif_themes' => ['sao bốn cánh'], 'repeat_mode' => 'mirrored', 'technique' => 'woodcut',
                    'layout_mode' => 'grid', 'frame_details' => ['viền lượn sóng'], 'frame_ratio' => 'square',
                ],
                'tag_suggestions' => ['trang trí cách điệu', 'Chữ mẫu'],
                'content_exclusions' => ['sample_text' => ['Chữ mẫu']],
                'style_summary' => 'Nét đều.',
            ] + $this->sampleLegacyDnaPayload(),
            palette: [
                ['hex' => '#F5E6D3', 'ratio' => 0.60, 'lab' => [91.5, 2.5, 11.2]],
                ['hex' => '#2E4057', 'ratio' => 0.40, 'lab' => [27.0, 2.0, -16.0]],
            ],
            onVisionRun: static function (AgentRunInputDto $input) use (&$calledAgents): void {
                $calledAgents[] = (string) $input->agentCodeOrId;
            },
        );

        $motifRef = $this->makeReference(VisualIngredientCategory::DecorationMotif->value);
        $frameRef = $this->makeReference(VisualIngredientCategory::LayoutFrame->value);
        $fullRef = $this->makeReference(VisualIngredientCategory::FullDesign->value);

        $analyzer = app(VisualStyleV2AnalyzerService::class);
        $motifAnalysis = $analyzer->analyzeReferenceV2(
            reference: $motifRef,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );
        $frameAnalysis = $analyzer->analyzeReferenceV2($frameRef, $this->onePixelPngAttachment());
        $fullAnalysis = $analyzer->analyzeReferenceV2(
            reference: $fullRef,
            attachment: $this->onePixelPngAttachment(),
            designType: VisualDesignType::PrintLabel->value,
        );

        $this->assertSame([
            VisualIngredientAnalyzerPreset::CODE,
            VisualIngredientAnalyzerPreset::CODE,
            VisualStyleDnaAnalyzerPreset::CODE,
        ], $calledAgents);

        $this->assertSame(VisualIngredientCategory::DecorationMotif->value, $motifAnalysis->ingredient_category);
        $this->assertSame(['sao bốn cánh'], $motifAnalysis->ingredient_dna_json['fields']['motif_themes']);
        $this->assertSame(['sao bốn cánh'], $motifAnalysis->raw_dna_json['decoration']['motif_groups']);
        $this->assertNull($motifAnalysis->raw_dna_json['design_type'] ?? null);
        $this->assertSame('square', $frameAnalysis->ingredient_dna_json['fields']['frame_ratio']);
        $this->assertSame(['viền lượn sóng'], $frameAnalysis->raw_dna_json['environment']['frame_details']);
        $this->assertStringNotContainsString('frame_ratio', json_encode($frameAnalysis->raw_dna_json));

        $builder = app(VisualStyleEmbeddingTextBuilder::class);
        $motif = $motifRef->fresh();
        $frame = $frameRef->fresh();
        $this->assertStringContainsString('sao bốn cánh', $motif->search_description);
        $this->assertStringContainsString('Khắc gỗ cổ điển', $motif->search_description);
        $this->assertStringContainsString('viền lượn sóng', $frame->search_description);
        $this->assertStringContainsString('Khung vuông', $frame->search_description);
        $this->assertStringContainsString('repeat_mode=mirrored', $builder->buildForReference($motif)->indexedText);
        $matches = app(VisualIngredientMatcherService::class)->matchCandidatesBySection('khung vuông, sao bốn cánh');
        $this->assertSame($frame->id, $matches['composition'][0]['reference_id']);
        $this->assertContains('vuông', $matches['composition'][0]['matched_keywords']);
        $this->assertSame($motif->id, $matches['decoration'][0]['reference_id']);
        $this->assertContains('cánh', $matches['decoration'][0]['matched_keywords']);
        $frame->search_description = 'Mô tả riêng của nhân viên';
        $this->assertStringContainsString('Khung vuông', $builder->buildForReference($frame)->indexedText);
        $this->assertStringContainsString('frame_details=viền lượn sóng', $builder->buildForReference($frame)->indexedText);
        foreach ([$motif, $frame] as $ref) {
            $this->assertSame(['trang trí cách điệu'], $ref->tags_json);
            $view = VisualReferenceResource::make($ref->fresh('latestAnalysis'))->resolve();
            $this->assertSame('ingredient', $view['latest_analysis']['dna_view']['source']);
            $items = array_column($view['latest_analysis']['dna_view']['groups'][0]['items'], 'values', 'key');
            $this->assertSame($ref->is($motif) ? ['Đối xứng qua gương'] : ['Khung vuông'], $items[$ref->is($motif) ? 'repeat_mode' : 'frame_ratio']);
            $ref->update(['ingredient_category' => $ref->is($motif) ? 'layout_frame' : 'decoration_motif']);
            $this->assertTrue(VisualReferenceResource::make($ref->fresh('latestAnalysis'))->resolve()['needs_reanalysis']);
        }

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
