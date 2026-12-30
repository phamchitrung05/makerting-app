<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Modules\Core\Contracts\PythonEngineClientContract;
use Modules\VisualStyle\DTOs\VisualExplorationPackRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMatchRequestDto;
use Modules\VisualStyle\Enums\VisualExplorationAngle;
use Modules\VisualStyle\Enums\VisualExplorationPackStatus;
use Modules\VisualStyle\Enums\VisualExplorationStrategy;
use Modules\VisualStyle\Enums\VisualExplorationVariantStatus;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleMixStatus;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualExplorationPack;
use Modules\VisualStyle\Models\VisualExplorationVariant;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Models\VisualStyleVersion;
use Modules\VisualStyle\Services\Exploration\CustomerVisualTasteService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationMatrixBuilder;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPackService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Matching\VisualIngredientMatcherService;
use Modules\VisualStyle\Services\Matching\VisualStyleMatchService;
use RuntimeException;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 2.2a — Lập công thức nhiều phương án
 * (0đ, chưa tạo ảnh) gồm `VisualExplorationPackRequestDto`,
 * `VisualExplorationMatrixBuilder`, `VisualExplorationPromptCompiler`
 * và `VisualExplorationPackService`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - setUp(): tắt embedding và giả lập Python client offline.
 * - test_plan_pack_balanced_4_creates_distinct_variants_and_isolated_branch_mixes():
 *   đủ kho (≥ 2 Style, 2 mẫu/ngăn) ra A–D đúng góc, hạng thực từ matcher, chữ ký và mix nhánh riêng.
 * - test_plan_pack_compiled_prompt_repeats_brief_once_and_filters_exact_text_to_render():
 *   qua `planPack()` thật, câu brief xuất hiện đúng 1 lần; `EXACT TEXT TO RENDER` sạch `last edit note` và `subject`.
 * - test_matrix_builder_handles_sparse_empty_and_wide_7_catalogs():
 *   kiểm thử ma trận với kho ít mẫu, chỉ 1 Style, kho rỗng và kho đủ xin 7 phương án.
 * - test_matrix_builder_downgrades_alt_style_palette_to_custom_hybrid_when_only_one_style():
 *   khi chỉ có 1 Style, công thức hạng (2,1,1,2,1) trùng `style_id` với A đổi góc sang `CustomHybrid`.
 * - test_prompt_compiler_scrubs_old_client_keeps_current_customer_and_caps_6000():
 *   kiểm thử bảo mật tên khách cũ/tên Style, giữ dấu & SĐT khách hiện tại, giữ hex, cắt DNA ≤ 6000.
 * - test_plan_pack_rejects_invalid_inputs_and_empty_catalog_without_persisting():
 *   đầu vào sai (brief rỗng, tỷ lệ lạ, caseId sai, kho rỗng) ném InvalidArgumentException, 0 pack.
 * - test_plan_pack_rolls_back_all_records_when_compiler_fails_midway():
 *   mock compiler ném lỗi ở slot 2 → rollback sạch 0 pack, 0 variant, 0 mix.
 * - bindOfflinePythonClient() / createPublishedStyle() / createIngredient(): tiện ích dựng dữ liệu test.
 * =====================================================================
 */
class VisualExplorationPackServiceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * CHỨC NĂNG: Tắt embedding và giả lập Python client offline để kiểm thử chạy nhanh, 0 gọi mạng.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: cập nhật config và container test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('visualstyle.embedding.enabled', false);
        $this->bindOfflinePythonClient();
    }

    /**
     * CHỨC NĂNG: Đủ kho (≥ 2 Style, 2 mẫu/ngăn) với `balanced_4` tạo đúng 4 phương án A–D
     *            đúng góc, đúng hạng Style/chất liệu theo kết quả matcher, chữ ký khác nhau đôi một,
     *            mix riêng trên `branch_case_id` không bị `superseded` và case gốc không có mix nào.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: tạo dữ liệu kho và 1 exploration pack trong DB test.
     */
    public function test_plan_pack_balanced_4_creates_distinct_variants_and_isolated_branch_mixes(): void
    {
        $briefText = 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen';

        $this->createPublishedStyle(
            name: 'Trà sen cổ điển truyền thống',
            description: 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen truyền thống',
            designType: 'print_label',
            dna: [
                'composition' => ['framing' => 'arched_frame', 'balance' => 'symmetrical'],
                'color_mood'  => ['palette_hex' => ['#F5EBD2', '#6B4C35'], 'mood' => 'classic_warm'],
                'typography'  => ['font_group' => 'calligraphy_brush'],
            ],
        );

        $this->createPublishedStyle(
            name: 'Trà sen cổ điển nhẹ nhàng',
            description: 'nhãn trà sen cổ điển vàng kem',
            designType: 'print_label',
            dna: [
                'composition' => ['framing' => 'clean_border', 'balance' => 'centered'],
                'color_mood'  => ['palette_hex' => ['#EFE6D5', '#3B5249'], 'mood' => 'botanical_soft'],
                'typography'  => ['font_group' => 'serif_classic'],
            ],
        );

        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thư pháp cọ trà sen cổ điển',
            searchDescription: 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen',
            tags: ['thư pháp', 'trà sen', 'cổ điển'],
            rawDna: ['typography' => ['font_group' => 'calligraphy_brush', 'weight' => 'medium']],
        );
        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thư pháp mảnh cổ điển',
            searchDescription: 'nhãn trà sen cổ điển thư pháp',
            tags: ['thư pháp', 'cổ điển'],
            rawDna: ['typography' => ['font_group' => 'serif_thin', 'weight' => 'light']],
        );

        $this->createIngredient(
            category: VisualIngredientCategory::LayoutFrame->value,
            title: 'Khung vòm trà sen cổ điển',
            searchDescription: 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen',
            tags: ['khung vòm', 'trà sen', 'cổ điển'],
            rawDna: ['composition' => ['framing' => 'arched_frame', 'balance' => 'symmetrical']],
        );
        $this->createIngredient(
            category: VisualIngredientCategory::LayoutFrame->value,
            title: 'Khung vòm thanh mảnh',
            searchDescription: 'nhãn trà sen cổ điển khung vòm',
            tags: ['khung vòm', 'cổ điển'],
            rawDna: ['composition' => ['framing' => 'oval_frame', 'balance' => 'centered']],
        );

        $this->createIngredient(
            category: VisualIngredientCategory::BackgroundTexture->value,
            title: 'Nền giấy vàng kem trà sen cổ điển',
            searchDescription: 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen',
            tags: ['vàng kem', 'trà sen', 'cổ điển'],
            rawDna: ['environment' => ['backdrop_type' => 'textured_cream_paper'], 'color_mood' => ['palette_hex' => ['#F5EBD2']]],
        );
        $this->createIngredient(
            category: VisualIngredientCategory::BackgroundTexture->value,
            title: 'Nền vàng kem mịn',
            searchDescription: 'nhãn trà sen cổ điển vàng kem',
            tags: ['vàng kem', 'cổ điển'],
            rawDna: ['environment' => ['backdrop_type' => 'smooth_ivory_paper'], 'color_mood' => ['palette_hex' => ['#FAF3E0']]],
        );

        $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa sen trà sen cổ điển',
            searchDescription: 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen',
            tags: ['hoa sen', 'trà sen', 'cổ điển'],
            rawDna: ['decoration' => ['motif_style' => 'lotus_ink_line']],
        );
        $this->createIngredient(
            category: VisualIngredientCategory::DecorationMotif->value,
            title: 'Họa tiết hoa sen tối giản',
            searchDescription: 'nhãn trà sen cổ điển hoa sen',
            tags: ['hoa sen', 'cổ điển'],
            rawDna: ['decoration' => ['motif_style' => 'minimal_lotus_outline']],
        );

        /** @var VisualStyleMatchService $styleMatcher */
        $styleMatcher = $this->app->make(VisualStyleMatchService::class);
        $matchResult = $styleMatcher->match(new VisualStyleMatchRequestDto(
            caseId: 'case-explore-balanced-01',
            queryText: $briefText,
            designType: 'print_label',
            printProfile: ['width_mm' => 40, 'height_mm' => 70, 'bleed_mm' => 2],
            topK: 3,
            persist: false,
        ));
        $this->assertGreaterThanOrEqual(2, count($matchResult->candidates));

        /** @var VisualIngredientMatcherService $ingredientMatcher */
        $ingredientMatcher = $this->app->make(VisualIngredientMatcherService::class);
        $matchedIngredients = $ingredientMatcher->matchCandidatesBySection($briefText, $matchResult->parsedBrief, 2);
        foreach (['typography', 'composition', 'environment', 'decoration'] as $section) {
            $this->assertCount(2, $matchedIngredients[$section], "Nhóm {$section} phải có đúng 2 mẫu.");
        }

        $styleRank1 = (int) $matchResult->candidates[0]['style_id'];
        $styleRank2 = (int) $matchResult->candidates[1]['style_id'];
        $typoRank1 = $matchedIngredients['typography'][0]['dna_source_token'];
        $typoRank2 = $matchedIngredients['typography'][1]['dna_source_token'];
        $compRank1 = $matchedIngredients['composition'][0]['dna_source_token'];
        $compRank2 = $matchedIngredients['composition'][1]['dna_source_token'];
        $envRank1 = $matchedIngredients['environment'][0]['dna_source_token'];
        $envRank2 = $matchedIngredients['environment'][1]['dna_source_token'];
        $decoRank1 = $matchedIngredients['decoration'][0]['dna_source_token'];
        $decoRank2 = $matchedIngredients['decoration'][1]['dna_source_token'];

        /** @var VisualExplorationPackService $service */
        $service = $this->app->make(VisualExplorationPackService::class);
        $dto = VisualExplorationPackRequestDto::fromArray([
            'case_id'       => 'case-explore-balanced-01',
            'brief_text'    => $briefText,
            'design_type'   => 'print_label',
            'strategy'      => 'balanced_4',
            'brief'         => ['brand_name' => 'CHÚT', 'phone' => '0909123456'],
            'print_profile' => ['width_mm' => 40, 'height_mm' => 70, 'bleed_mm' => 2],
        ]);

        $pack = $service->planPack($dto);

        $this->assertSame('case-explore-balanced-01', $pack->case_id);
        $this->assertSame('print_label', $pack->design_type);
        $this->assertSame(VisualExplorationStrategy::Balanced4, $pack->strategy);
        $this->assertSame(VisualExplorationPackStatus::Planned, $pack->status);
        $this->assertSame(4, $pack->variant_count);
        $this->assertCount(4, $pack->variants);

        $expected = [
            0 => [
                'slot'  => 'A',
                'angle' => VisualExplorationAngle::BestFit,
                'style' => $styleRank1,
                'dna'   => [
                    'typography'  => $typoRank1,
                    'composition' => $compRank1,
                    'environment' => $envRank1,
                    'decoration'  => $decoRank1,
                ],
            ],
            1 => [
                'slot'  => 'B',
                'angle' => VisualExplorationAngle::AltTypography,
                'style' => $styleRank1,
                'dna'   => [
                    'typography'  => $typoRank2,
                    'composition' => $compRank2,
                    'environment' => $envRank1,
                    'decoration'  => $decoRank1,
                ],
            ],
            2 => [
                'slot'  => 'C',
                'angle' => VisualExplorationAngle::AltStylePalette,
                'style' => $styleRank2,
                'dna'   => [
                    'typography'  => $typoRank1,
                    'composition' => $compRank1,
                    'environment' => $envRank2,
                    'decoration'  => $decoRank1,
                ],
            ],
            3 => [
                'slot'  => 'D',
                'angle' => VisualExplorationAngle::AltMotifCreative,
                'style' => $styleRank1,
                'dna'   => [
                    'typography'  => $typoRank1,
                    'composition' => $compRank1,
                    'environment' => $envRank1,
                    'decoration'  => $decoRank2,
                ],
            ],
        ];

        // Không truyền tỷ lệ ảnh -> tự chọn tỷ lệ gần khổ in 40x70mm; giải thích phải ghi tên Style thật.
        $this->assertSame('9:16', $pack->aspect_ratio);
        $this->assertStringContainsString('Nền: ' . $pack->variants[0]->style->name, (string) $pack->variants[0]->rationale_text);
        $this->assertStringContainsString('Nền: ' . $pack->variants[2]->style->name, (string) $pack->variants[2]->rationale_text);

        $signatures = [];
        $mixIds = [];

        foreach ($pack->variants as $index => $variant) {
            $exp = $expected[$index];
            $this->assertSame($exp['slot'], $variant->slot_code);
            $this->assertSame($index + 1, $variant->sort_order);
            $this->assertSame($exp['angle'], $variant->angle_key);
            $this->assertSame($exp['style'], $variant->style_id);
            $this->assertSame($exp['dna'], $variant->dna_sources_json);
            $this->assertSame(VisualExplorationVariantStatus::Planned, $variant->status);
            $this->assertSame(
                VisualExplorationVariant::makeBranchCaseId('case-explore-balanced-01', (int) $pack->id, $exp['slot']),
                $variant->branch_case_id,
            );
            $this->assertNotEmpty($variant->compiled_prompt_text);
            $this->assertNotEmpty($variant->negative_prompt_text);
            $this->assertStringContainsString('CHÚT', (string) $variant->compiled_prompt_text);
            $this->assertStringContainsString('0909123456', (string) $variant->compiled_prompt_text);

            if ($index === 0) {
                $this->assertStringNotContainsString('Khác phương án A', (string) $variant->rationale_text);
            } else {
                $this->assertStringContainsString('Khác phương án A', (string) $variant->rationale_text);
            }

            $sortedDna = $variant->dna_sources_json ?? [];
            ksort($sortedDna);
            $signatures[] = json_encode(['style_id' => $variant->style_id, 'dna' => $sortedDna]);

            $this->assertNotNull($variant->visual_style_mix_id);
            $mixIds[] = $variant->visual_style_mix_id;

            $mix = VisualStyleMix::query()->find($variant->visual_style_mix_id);
            $this->assertNotNull($mix);
            $this->assertSame($variant->branch_case_id, $mix->case_id);
            $this->assertNotSame(VisualStyleMixStatus::Superseded, $mix->status);
        }

        $this->assertCount(4, array_unique($signatures));
        $this->assertCount(4, array_unique($mixIds));
        $this->assertSame(0, VisualStyleMix::query()->where('case_id', 'case-explore-balanced-01')->count());
    }

    /**
     * CHỨC NĂNG: Qua `planPack()` thật, câu `briefText` chỉ xuất hiện đúng 1 lần trong prompt
     *            (không bị lặp do `last_edit_note`) và mục `EXACT TEXT TO RENDER` không chứa
     *            `last edit note` hay `subject`, trong khi `DESIGN DETAILS` giữ các trường hướng dẫn.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: tạo 1 style và 1 pack trong DB test.
     */
    public function test_plan_pack_compiled_prompt_repeats_brief_once_and_filters_exact_text_to_render(): void
    {
        $briefText = 'Thiết kế nhãn trà sen cổ điển trang nhã cho hộp quà Tết';

        $this->createPublishedStyle(
            name: 'Nhãn trà sen cổ điển',
            description: 'nhãn trà sen cổ điển trang nhã hộp quà Tết',
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'arched_frame']],
        );

        /** @var VisualExplorationPackService $service */
        $service = $this->app->make(VisualExplorationPackService::class);
        $pack = $service->planPack(new VisualExplorationPackRequestDto(
            caseId: 'case-exact-text-filter',
            briefText: $briefText,
            designType: 'print_label',
            strategy: VisualExplorationStrategy::Quick3,
            brief: [
                'brand_name'  => 'CHÚT',
                'phone'       => '0909123456',
                'extra_texts' => ['Trà ướp sen Tây Hồ', '100g'],
                'subject'     => 'hộp trà sen',
                'quantity'    => 500,
            ],
        ));

        $prompt = (string) $pack->variants->first()->compiled_prompt_text;

        $this->assertSame(1, substr_count($prompt, $briefText));
        $this->assertStringNotContainsString('last edit note', mb_strtolower($prompt, 'UTF-8'));
        $this->assertStringNotContainsString('last_edit_note', mb_strtolower($prompt, 'UTF-8'));

        $this->assertMatchesRegularExpression(
            '/EXACT TEXT TO RENDER[^\n]*\n(.*?)\n\nDESIGN DETAILS \(for guidance, do not print\):\n(.*?)(?:\n\n|$)/s',
            $prompt,
        );
        preg_match(
            '/EXACT TEXT TO RENDER[^\n]*\n(.*?)\n\nDESIGN DETAILS \(for guidance, do not print\):\n(.*?)(?:\n\n|$)/s',
            $prompt,
            $matches,
        );

        $exactSection = $matches[1] ?? '';
        $detailsSection = $matches[2] ?? '';

        $this->assertStringContainsString('- brand name: "CHÚT"', $exactSection);
        $this->assertStringContainsString('- phone: "0909123456"', $exactSection);
        $this->assertStringContainsString('- extra text: "Trà ướp sen Tây Hồ"', $exactSection);
        $this->assertStringContainsString('- extra text: "100g"', $exactSection);
        $this->assertStringNotContainsString('last edit note', mb_strtolower($exactSection, 'UTF-8'));
        $this->assertStringNotContainsString('subject', mb_strtolower($exactSection, 'UTF-8'));
        $this->assertStringNotContainsString('quantity', mb_strtolower($exactSection, 'UTF-8'));

        $this->assertStringContainsString('- subject: hộp trà sen', $detailsSection);
        $this->assertStringContainsString('- quantity: 500', $detailsSection);
        $this->assertStringNotContainsString('last edit note', mb_strtolower($detailsSection, 'UTF-8'));
    }

    /**
     * CHỨC NĂNG: Kiểm thử `VisualExplorationMatrixBuilder` với các tình huống kho
     *            1 Style + 2 chữ (xin 7 → 2), chỉ 1 Style (→ 1), rỗng hết (→ []),
     *            và đủ kho xin 7 (→ 7 công thức khác nhau slot A..G).
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_matrix_builder_handles_sparse_empty_and_wide_7_catalogs(): void
    {
        $builder = new VisualExplorationMatrixBuilder();

        // 1. Kho 1 Style + 2 mẫu chữ, các nhóm khác rỗng, xin 7 -> chỉ ra 2 công thức.
        $sparse = $builder->build(
            styles: [['style_id' => 10, 'name' => 'Trà cổ điển']],
            ingredientsBySection: [
                'typography'  => [
                    ['reference_id' => 21, 'dna_source_token' => 'ref:21', 'title' => 'Thư pháp cọ', 'score' => 0.9],
                    ['reference_id' => 22, 'dna_source_token' => 'ref:22', 'title' => 'Chữ chân phương', 'score' => 0.8],
                ],
                'composition' => [],
                'environment' => [],
                'decoration'  => [],
            ],
            count: 7,
        );

        $this->assertCount(2, $sparse);
        $this->assertSame(['A', 'B'], array_column($sparse, 'slot_code'));
        $this->assertSame(['typography' => 'ref:21'], $sparse[0]['dna_sources']);
        $this->assertSame(['typography' => 'ref:22'], $sparse[1]['dna_sources']);
        $this->assertStringNotContainsString('Khác phương án A', $sparse[0]['rationale']);
        $this->assertStringContainsString('Khác phương án A ở: chữ', $sparse[1]['rationale']);

        // 2. Chỉ có 1 Style, 4 nhóm chất liệu rỗng -> chỉ ra 1 công thức.
        $styleOnly = $builder->build(
            styles: [['style_id' => 10, 'name' => 'Trà cổ điển']],
            ingredientsBySection: [
                'typography'  => [],
                'composition' => [],
                'environment' => [],
                'decoration'  => [],
            ],
            count: 7,
        );

        $this->assertCount(1, $styleOnly);
        $this->assertSame('A', $styleOnly[0]['slot_code']);
        $this->assertSame(10, $styleOnly[0]['style_id']);
        $this->assertSame([], $styleOnly[0]['dna_sources']);

        // 3. Kho rỗng hoàn toàn -> [].
        $empty = $builder->build(
            styles: [],
            ingredientsBySection: [
                'typography'  => [],
                'composition' => [],
                'environment' => [],
                'decoration'  => [],
            ],
            count: 4,
        );
        $this->assertSame([], $empty);

        // 4. Kho đủ (3 Style, 2 mẫu/ngăn) xin 7 -> 7 công thức khác nhau đôi một, slot A..G.
        $wide = $builder->build(
            styles: [
                ['style_id' => 1, 'name' => 'Style Một'],
                ['style_id' => 2, 'name' => 'Style Hai'],
                ['style_id' => 3, 'name' => 'Style Ba'],
            ],
            ingredientsBySection: [
                'typography'  => [
                    ['reference_id' => 11, 'dna_source_token' => 'ref:11', 'title' => 'Chữ 1', 'score' => 0.9],
                    ['reference_id' => 12, 'dna_source_token' => 'ref:12', 'title' => 'Chữ 2', 'score' => 0.8],
                ],
                'composition' => [
                    ['reference_id' => 21, 'dna_source_token' => 'ref:21', 'title' => 'Khung 1', 'score' => 0.9],
                    ['reference_id' => 22, 'dna_source_token' => 'ref:22', 'title' => 'Khung 2', 'score' => 0.8],
                ],
                'environment' => [
                    ['reference_id' => 31, 'dna_source_token' => 'ref:31', 'title' => 'Nền 1', 'score' => 0.9],
                    ['reference_id' => 32, 'dna_source_token' => 'ref:32', 'title' => 'Nền 2', 'score' => 0.8],
                ],
                'decoration'  => [
                    ['reference_id' => 41, 'dna_source_token' => 'ref:41', 'title' => 'Họa tiết 1', 'score' => 0.9],
                    ['reference_id' => 42, 'dna_source_token' => 'ref:42', 'title' => 'Họa tiết 2', 'score' => 0.8],
                ],
            ],
            count: 7,
        );

        $this->assertCount(7, $wide);
        $this->assertSame(['A', 'B', 'C', 'D', 'E', 'F', 'G'], array_column($wide, 'slot_code'));

        $wideSignatures = array_map(static function (array $formula): string {
            $sources = $formula['dna_sources'];
            ksort($sources);

            return (string) json_encode(['style_id' => $formula['style_id'], 'dna_sources' => $sources]);
        }, $wide);
        $this->assertCount(7, array_unique($wideSignatures));
    }

    /**
     * CHỨC NĂNG: Khi kho chỉ có 1 Style, công thức hạng (2,1,1,2,1) thực chất không đổi
     *            `style_id` so với phương án A nên góc phải đổi từ `AltStylePalette` sang `CustomHybrid`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_matrix_builder_downgrades_alt_style_palette_to_custom_hybrid_when_only_one_style(): void
    {
        $builder = new VisualExplorationMatrixBuilder();

        $formulas = $builder->build(
            styles: [['style_id' => 10, 'name' => 'Style Duy Nhất']],
            ingredientsBySection: [
                'typography'  => [
                    ['reference_id' => 11, 'dna_source_token' => 'ref:11', 'title' => 'Chữ 1', 'score' => 0.9],
                    ['reference_id' => 12, 'dna_source_token' => 'ref:12', 'title' => 'Chữ 2', 'score' => 0.8],
                ],
                'composition' => [
                    ['reference_id' => 21, 'dna_source_token' => 'ref:21', 'title' => 'Khung 1', 'score' => 0.9],
                    ['reference_id' => 22, 'dna_source_token' => 'ref:22', 'title' => 'Khung 2', 'score' => 0.8],
                ],
                'environment' => [
                    ['reference_id' => 31, 'dna_source_token' => 'ref:31', 'title' => 'Nền 1', 'score' => 0.9],
                    ['reference_id' => 32, 'dna_source_token' => 'ref:32', 'title' => 'Nền 2', 'score' => 0.8],
                ],
                'decoration'  => [
                    ['reference_id' => 41, 'dna_source_token' => 'ref:41', 'title' => 'Họa tiết 1', 'score' => 0.9],
                    ['reference_id' => 42, 'dna_source_token' => 'ref:42', 'title' => 'Họa tiết 2', 'score' => 0.8],
                ],
            ],
            count: 4,
        );

        $this->assertCount(4, $formulas);
        $this->assertSame(VisualExplorationAngle::BestFit, $formulas[0]['angle']);
        $this->assertSame(VisualExplorationAngle::AltTypography, $formulas[1]['angle']);
        $this->assertSame(VisualExplorationAngle::CustomHybrid, $formulas[2]['angle']);
        $this->assertSame(10, $formulas[2]['style_id']);
        $this->assertSame('ref:32', $formulas[2]['dna_sources']['environment']);
        $this->assertStringContainsString(VisualExplorationAngle::CustomHybrid->label(), $formulas[2]['label']);
        $this->assertSame(VisualExplorationAngle::AltMotifCreative, $formulas[3]['angle']);
    }

    /**
     * CHỨC NĂNG: Kiểm thử `VisualExplorationPromptCompiler` bảo mật thông tin khách cũ
     *            và tên Style, giữ nguyên thương hiệu/SĐT có dấu của khách hiện tại, giữ mã
     *            hex và giới hạn prompt ≤ 6000 ký tự khi DNA rất dài.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_prompt_compiler_scrubs_old_client_keeps_current_customer_and_caps_6000(): void
    {
        /** @var VisualExplorationPromptCompiler $compiler */
        $compiler = $this->app->make(VisualExplorationPromptCompiler::class);

        $payload = [
            'design_type' => 'print_label',
            'base_style'  => ['id' => 99, 'name' => 'Style Nội Bộ Secret 99', 'version' => 2],
            'dna'         => [
                'composition' => [
                    'framing' => 'arched_frame',
                    'notes'   => 'Bố cục nhãn mẫu Trà Hoàng Kim cổ điển',
                ],
                'color_mood'  => [
                    'palette_hex' => ['#F5EBD2', '#6B4C35'],
                    'tone'        => 'warm_cream liên hệ 0988777666',
                ],
            ],
            'subject_rules' => [
                'preserve'  => ['giữ tỷ lệ khung nhãn của Trà Hoàng Kim'],
                'forbidden' => ['logo Trà Hoàng Kim', 'blurry_edges', 'watermark'],
            ],
            'customer_brief' => [
                'brand_name'     => 'CHÚT Trà Sen Phố Cổ',
                'phone'          => '0909123456',
                'last_edit_note' => 'Ghi chú sửa gần nhất không được đưa vào prompt',
                'subject'        => 'trà ướp sen',
                'empty_val'      => '',
                'flag_bool'      => true,
            ],
            'print_profile' => [
                'width_mm'  => 40,
                'height_mm' => 70,
                'bleed_mm'  => 2,
            ],
            'allowed_reference_ids'    => [12, 34],
            'do_not_copy_from_samples' => ['Trà Hoàng Kim', '0988777666'],
            'warnings'                 => ['Cảnh báo nội bộ không được lọt vào prompt'],
        ];

        $briefText = 'Thiết kế tem nhãn trà ướp sen cho thương hiệu CHÚT Trà Sen Phố Cổ, phong cách trang nhã';
        $compiled = $compiler->compile($payload, $briefText, '3:4');

        $prompt = $compiled['prompt'];
        $negative = (string) $compiled['negative_prompt'];

        $this->assertStringNotContainsString('Trà Hoàng Kim', $prompt);
        $this->assertStringNotContainsString('Trà Hoàng Kim', $negative);
        $this->assertStringNotContainsString('0988777666', $prompt);
        $this->assertStringNotContainsString('0988777666', $negative);
        $this->assertStringNotContainsString('Style Nội Bộ Secret 99', $prompt);
        $this->assertStringNotContainsString('Style Nội Bộ Secret 99', $negative);
        $this->assertStringNotContainsString('Cảnh báo nội bộ không được lọt vào prompt', $prompt);
        $this->assertStringNotContainsString('Cảnh báo nội bộ không được lọt vào prompt', $negative);
        $this->assertStringNotContainsString('Ghi chú sửa gần nhất không được đưa vào prompt', $prompt);

        $this->assertStringContainsString('flat 2D print artwork', $prompt);
        $this->assertStringContainsString('- brand name: "CHÚT Trà Sen Phố Cổ"', $prompt);
        $this->assertStringContainsString('- phone: "0909123456"', $prompt);
        $this->assertStringContainsString("DESIGN DETAILS (for guidance, do not print):\n- subject: trà ướp sen", $prompt);
        $this->assertStringContainsString('#F5EBD2', $prompt);
        $this->assertStringContainsString('#6B4C35', $prompt);
        $this->assertStringContainsString('arched frame', $prompt);
        $this->assertStringContainsString('blurry edges', $negative);
        $this->assertStringContainsString('watermark', $negative);
        $this->assertSame(1, substr_count(mb_strtolower($negative, 'UTF-8'), 'watermark'));

        // Trường hợp DNA rất dài (> 10.000 ký tự) -> prompt <= 6000 mà yêu cầu khách, chữ in & hướng dẫn còn đủ.
        $hugeDna = [];
        for ($i = 1; $i <= 12; $i++) {
            $hugeDna['section_' . $i] = [
                'detail_a' => str_repeat('hoa văn truyền thống tinh tế ', 40),
                'detail_b' => str_repeat('chất liệu giấy mỹ thuật cao cấp ', 40),
            ];
        }

        $hugePayload = array_merge($payload, ['dna' => $hugeDna]);
        $compiledHuge = $compiler->compile($hugePayload, $briefText, '1:1');

        $this->assertLessThanOrEqual(6000, mb_strlen($compiledHuge['prompt'], 'UTF-8'));
        $this->assertStringContainsString($briefText, $compiledHuge['prompt']);
        $this->assertStringContainsString('- brand name: "CHÚT Trà Sen Phố Cổ"', $compiledHuge['prompt']);
        $this->assertStringContainsString('- phone: "0909123456"', $compiledHuge['prompt']);
        $this->assertStringContainsString('- subject: trà ướp sen', $compiledHuge['prompt']);
    }

    /**
     * CHỨC NĂNG: Đầu vào sai (brief rỗng, tỷ lệ lạ, caseId sai) hoặc kho rỗng đều
     *            ném `InvalidArgumentException` và không để lại bản ghi pack nào.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không ghi pack.
     */
    public function test_plan_pack_rejects_invalid_inputs_and_empty_catalog_without_persisting(): void
    {
        /** @var VisualExplorationPackService $service */
        $service = $this->app->make(VisualExplorationPackService::class);

        $invalidRequests = [
            new VisualExplorationPackRequestDto(caseId: 'case-1', briefText: '   '),
            new VisualExplorationPackRequestDto(caseId: 'case-2', briefText: 'nhãn trà sen', aspectRatio: '99:1'),
            new VisualExplorationPackRequestDto(caseId: '', briefText: 'nhãn trà sen'),
            new VisualExplorationPackRequestDto(caseId: str_repeat('a', 121), briefText: 'nhãn trà sen'),
            new VisualExplorationPackRequestDto(caseId: 'case-empty-catalog', briefText: 'nhãn trà sen cổ điển'),
        ];

        foreach ($invalidRequests as $dto) {
            try {
                $service->planPack($dto);
                $this->fail('Kỳ vọng ném InvalidArgumentException nhưng không có ngoại lệ.');
            } catch (InvalidArgumentException $e) {
                $this->assertNotSame('', trim($e->getMessage()));
            }
        }

        $this->assertSame(0, VisualExplorationPack::query()->count());
        $this->assertSame(0, VisualExplorationVariant::query()->count());
        $this->assertSame(0, VisualStyleMix::query()->count());
    }

    /**
     * CHỨC NĂNG: Khi biên dịch prompt gặp lỗi giữa chừng ở slot 2, toàn bộ
     *            transaction bị rollback (0 pack, 0 variant, 0 mix).
     * INPUT : không. OUTPUT: void. SIDE EFFECT: kiểm chứng rollback transaction.
     */
    public function test_plan_pack_rolls_back_all_records_when_compiler_fails_midway(): void
    {
        $briefText = 'nhãn trà sen cổ điển thư pháp';

        $this->createPublishedStyle(
            name: 'Trà sen cổ điển',
            description: 'nhãn trà sen cổ điển thư pháp',
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'arched_frame']],
        );

        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thư pháp trà sen cổ điển 1',
            searchDescription: 'nhãn trà sen cổ điển thư pháp',
            tags: ['thư pháp', 'trà sen', 'cổ điển'],
            rawDna: ['typography' => ['font_group' => 'calligraphy']],
        );
        $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thư pháp trà sen cổ điển 2',
            searchDescription: 'nhãn trà sen cổ điển thư pháp mảnh',
            tags: ['thư pháp', 'trà sen'],
            rawDna: ['typography' => ['font_group' => 'serif']],
        );

        $failingCompiler = $this->createMock(VisualExplorationPromptCompiler::class);
        $callCount = 0;
        $failingCompiler->method('compile')
            ->willReturnCallback(function () use (&$callCount): array {
                $callCount++;
                if ($callCount === 2) {
                    throw new RuntimeException('Giả lập lỗi biên dịch ở slot 2');
                }

                return [
                    'prompt'          => 'Prompt hợp lệ cho slot 1',
                    'negative_prompt' => 'watermark',
                ];
            });

        $this->app->instance(VisualExplorationPromptCompiler::class, $failingCompiler);

        /** @var VisualExplorationPackService $service */
        $service = $this->app->make(VisualExplorationPackService::class);

        try {
            $service->planPack(new VisualExplorationPackRequestDto(
                caseId: 'case-rollback-midway',
                briefText: $briefText,
                designType: 'print_label',
                strategy: VisualExplorationStrategy::Quick3,
            ));
            $this->fail('Kỳ vọng ném RuntimeException ở slot 2.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('slot 2', $e->getMessage());
        }

        $this->assertSame(2, $callCount);
        $this->assertSame(0, VisualExplorationPack::query()->count());
        $this->assertSame(0, VisualExplorationVariant::query()->count());
        $this->assertSame(0, VisualStyleMix::query()->count());
    }

    /**
     * CHỨC NĂNG: Khách cũ chọn `wide_6` sinh đúng 1 slot `customer_history` theo công thức
     *            cũ (đúng Style + `dna_sources` + rationale dạng `Mẫu #id`); `balanced_4` không có slot này.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi dữ liệu kho, pack cũ và pack mới trong DB test.
     */
    public function test_plan_pack_wide_6_includes_customer_history_slot_and_balanced_4_omits_it(): void
    {
        $briefText = 'nhãn trà sen cổ điển thư pháp khung vòm vàng kem hoa sen';
        $this->createPublishedStyle(
            name: 'Trà sen cổ điển 1',
            description: $briefText,
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'arched_frame']],
        );
        $this->createPublishedStyle(
            name: 'Trà sen cổ điển 2',
            description: 'nhãn trà sen cổ điển vàng kem',
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'oval_frame']],
        );
        $oldStyle = $this->createPublishedStyle(
            name: 'Hội An hoài niệm',
            description: 'phong cách đèn lồng xưa',
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'vintage_border']],
        );

        foreach ([
            VisualIngredientCategory::Typography->value        => 'typography',
            VisualIngredientCategory::LayoutFrame->value       => 'composition',
            VisualIngredientCategory::BackgroundTexture->value => 'environment',
            VisualIngredientCategory::DecorationMotif->value   => 'decoration',
        ] as $category => $section) {
            $this->createIngredient($category, "Mẫu {$section} 1", $briefText, ['trà sen', 'cổ điển'], [$section => ['v' => 1]]);
            $this->createIngredient($category, "Mẫu {$section} 2", 'nhãn trà sen cổ điển', ['trà sen'], [$section => ['v' => 2]]);
        }

        $oldTypo = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Chữ gỗ cổ',
            searchDescription: 'kiểu chữ mộc bản xưa',
            tags: ['mộc bản'],
            rawDna: ['typography' => ['font_group' => 'woodblock']],
        );

        $customerId = 501;
        $oldMix = VisualStyleMix::query()->create([
            'case_id'          => 'case-old-501',
            'style_id'         => $oldStyle->id,
            'design_type'      => 'print_label',
            'dna_sources_json' => ['typography' => 'ref:' . $oldTypo->id],
            'status'           => VisualStyleMixStatus::Locked,
            'locked_by_user'   => true,
        ]);
        VisualExplorationPack::query()->create([
            'case_id'            => 'case-old-501',
            'customer_id'        => $customerId,
            'design_type'        => 'print_label',
            'brief_text'         => 'nhãn cũ',
            'status'             => VisualExplorationPackStatus::Selected,
            'locked_case_mix_id' => $oldMix->id,
            'selected_at'        => now()->subDays(5),
        ]);
        $this->app->make(CustomerVisualTasteService::class)->rebuildProfile($customerId);

        /** @var VisualExplorationPackService $service */
        $service = $this->app->make(VisualExplorationPackService::class);
        $widePack = $service->planPack(new VisualExplorationPackRequestDto(
            caseId: 'case-wide-501',
            briefText: $briefText,
            designType: 'print_label',
            strategy: VisualExplorationStrategy::Wide6,
            customerId: $customerId,
        ));

        $historyVariants = $widePack->variants->filter(
            static fn (VisualExplorationVariant $v): bool => $v->angle_key === VisualExplorationAngle::CustomerHistory,
        )->values();
        $this->assertCount(1, $historyVariants);
        $this->assertSame($oldStyle->id, $historyVariants[0]->style_id);
        $this->assertSame(['typography' => 'ref:' . $oldTypo->id], $historyVariants[0]->dna_sources_json);
        $this->assertStringContainsString('Mẫu #' . $oldTypo->id, (string) $historyVariants[0]->rationale_text);

        // balanced_4 (< 5) không chèn slot customer_history.
        $balancedPack = $service->planPack(new VisualExplorationPackRequestDto(
            caseId: 'case-balanced-501',
            briefText: $briefText,
            designType: 'print_label',
            strategy: VisualExplorationStrategy::Balanced4,
            customerId: $customerId,
        ));
        $this->assertCount(4, $balancedPack->variants);
        $this->assertSame(
            0,
            $balancedPack->variants->where('angle_key', VisualExplorationAngle::CustomerHistory)->count(),
        );
    }

    /**
     * CHỨC NĂNG: Hai chất liệu ngang điểm → mẫu khách từng chốt được boost lên hạng 1;
     *            khi brief ghi "đổi phong cách mới" → không boost và không có slot `customer_history`.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: ghi dữ liệu test vào DB.
     */
    public function test_plan_pack_boosts_tied_ingredient_and_skips_taste_when_brief_requests_fresh_style(): void
    {
        $briefText = 'nhãn trà sen cổ điển thư pháp';
        $style = $this->createPublishedStyle(
            name: 'Trà sen cổ điển',
            description: $briefText,
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'arched_frame']],
        );
        $oldStyle = $this->createPublishedStyle(
            name: 'Trà cung đình xưa',
            description: 'mẫu cung đình Huế',
            designType: 'print_label',
            dna: ['composition' => ['framing' => 'royal_frame']],
        );

        // Hai mẫu chữ có mô tả, tag và DNA hoàn toàn giống nhau để ngang điểm gốc.
        $typoA = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thư pháp cổ điển A',
            searchDescription: $briefText,
            tags: ['thư pháp', 'trà sen', 'cổ điển'],
            rawDna: ['typography' => ['font_group' => 'calligraphy_brush']],
        );
        $typoB = $this->createIngredient(
            category: VisualIngredientCategory::Typography->value,
            title: 'Thư pháp cổ điển B',
            searchDescription: $briefText,
            tags: ['thư pháp', 'trà sen', 'cổ điển'],
            rawDna: ['typography' => ['font_group' => 'calligraphy_brush']],
        );

        /** @var VisualIngredientMatcherService $ingredientMatcher */
        $ingredientMatcher = $this->app->make(VisualIngredientMatcherService::class);
        $baseline = $ingredientMatcher->matchCandidatesBySection($briefText, [], 2);
        $this->assertCount(2, $baseline['typography']);
        $baselineRank1Id = (int) $baseline['typography'][0]['reference_id'];
        $baselineRank2Id = (int) $baseline['typography'][1]['reference_id'];
        $this->assertContains($baselineRank1Id, [$typoA->id, $typoB->id]);
        $this->assertContains($baselineRank2Id, [$typoA->id, $typoB->id]);

        // Khách từng chốt mẫu đang đứng hạng 2 -> phải được boost lên hạng 1.
        $customerId = 502;
        $oldMix = VisualStyleMix::query()->create([
            'case_id'          => 'case-old-502',
            'style_id'         => $oldStyle->id,
            'design_type'      => 'print_label',
            'dna_sources_json' => ['typography' => 'ref:' . $baselineRank2Id],
            'status'           => VisualStyleMixStatus::Locked,
            'locked_by_user'   => true,
        ]);
        VisualExplorationPack::query()->create([
            'case_id'            => 'case-old-502',
            'customer_id'        => $customerId,
            'design_type'        => 'print_label',
            'brief_text'         => 'nhãn trà cũ',
            'status'             => VisualExplorationPackStatus::Selected,
            'locked_case_mix_id' => $oldMix->id,
            'selected_at'        => now(),
        ]);
        $this->app->make(CustomerVisualTasteService::class)->rebuildProfile($customerId);

        /** @var VisualExplorationPackService $service */
        $service = $this->app->make(VisualExplorationPackService::class);
        $boostedPack = $service->planPack(new VisualExplorationPackRequestDto(
            caseId: 'case-boosted-502',
            briefText: $briefText,
            designType: 'print_label',
            strategy: VisualExplorationStrategy::Balanced4,
            customerId: $customerId,
        ));
        $this->assertSame(
            'ref:' . $baselineRank2Id,
            $boostedPack->variants[0]->dna_sources_json['typography'] ?? null,
        );

        // Brief đòi "đổi phong cách mới" -> không boost và không chèn slot customer_history.
        $freshPack = $service->planPack(new VisualExplorationPackRequestDto(
            caseId: 'case-fresh-502',
            briefText: $briefText . ', đổi phong cách mới',
            designType: 'print_label',
            strategy: VisualExplorationStrategy::Wide6,
            customerId: $customerId,
        ));
        $this->assertSame(
            'ref:' . $baselineRank1Id,
            $freshPack->variants[0]->dna_sources_json['typography'] ?? null,
        );
        $this->assertSame(
            0,
            $freshPack->variants->where('angle_key', VisualExplorationAngle::CustomerHistory)->count(),
        );
        $this->assertNotNull($style->id);
    }

    /**
     * CHỨC NĂNG: `VisualExplorationMatrixBuilder` khi công thức gu cũ trùng hệt phương án A
     *            thì khử trùng, không tạo phương án lặp lại.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: không.
     */
    public function test_matrix_builder_deduplicates_history_formula_identical_to_variant_a(): void
    {
        /** @var VisualExplorationMatrixBuilder $builder */
        $builder = $this->app->make(VisualExplorationMatrixBuilder::class);

        $styles = [
            ['style_id' => 10, 'name' => 'Trà sen cổ điển'],
            ['style_id' => 20, 'name' => 'Trà sen hiện đại'],
        ];
        $ingredients = [
            'typography'  => [['reference_id' => 101, 'dna_source_token' => 'ref:101', 'title' => 'Chữ 1'], ['reference_id' => 102, 'dna_source_token' => 'ref:102', 'title' => 'Chữ 2']],
            'composition' => [['reference_id' => 201, 'dna_source_token' => 'ref:201', 'title' => 'Khung 1'], ['reference_id' => 202, 'dna_source_token' => 'ref:202', 'title' => 'Khung 2']],
            'environment' => [['reference_id' => 301, 'dna_source_token' => 'ref:301', 'title' => 'Nền 1'], ['reference_id' => 302, 'dna_source_token' => 'ref:302', 'title' => 'Nền 2']],
            'decoration'  => [['reference_id' => 401, 'dna_source_token' => 'ref:401', 'title' => 'Họa tiết 1'], ['reference_id' => 402, 'dna_source_token' => 'ref:402', 'title' => 'Họa tiết 2']],
        ];

        $sameAsVariantA = [
            'style_id'    => 10,
            'name'        => 'Trà sen cổ điển',
            'dna_sources' => [
                'typography'  => 'ref:101',
                'composition' => 'ref:201',
                'environment' => 'ref:301',
                'decoration'  => 'ref:401',
            ],
        ];

        $formulas = $builder->build($styles, $ingredients, 6, $sameAsVariantA);

        $this->assertCount(6, $formulas);
        $signatures = [];
        foreach ($formulas as $formula) {
            $this->assertNotSame(VisualExplorationAngle::CustomerHistory, $formula['angle']);
            $dna = $formula['dna_sources'];
            ksort($dna);
            $signatures[] = json_encode(['style_id' => $formula['style_id'], 'dna' => $dna]);
        }
        $this->assertCount(6, array_unique($signatures));
    }

    /**
     * CHỨC NĂNG: Giả lập `PythonEngineClientContract` offline để không gọi mạng khi chạy test.
     * INPUT : không. OUTPUT: void. SIDE EFFECT: bind instance giả vào container.
     */
    private function bindOfflinePythonClient(): void
    {
        $offlinePython = new class implements PythonEngineClientContract
        {
            public function health(): array
            {
                return ['status' => 'offline'];
            }

            public function postJson(string $uri, array $payload = [], ?int $timeoutSeconds = null): array
            {
                throw new RuntimeException('Python engine disabled in feature test');
            }

            public function baseUrl(): string
            {
                return 'http://127.0.0.1:8001';
            }
        };

        $this->app->instance(PythonEngineClientContract::class, $offlinePython);
    }

    /**
     * CHỨC NĂNG: Tạo 1 `VisualStyle` đang active kèm snapshot `VisualStyleVersion` đã phát hành.
     * INPUT : name, description, designType, dna.
     * OUTPUT: VisualStyle. SIDE EFFECT: ghi `visual_styles` và `visual_style_versions`.
     *
     * @param  array<string, mixed>  $dna
     */
    private function createPublishedStyle(
        string $name,
        string $description,
        string $designType,
        array $dna,
    ): VisualStyle {
        $style = VisualStyle::query()->create([
            'name'                  => $name,
            'description'           => $description,
            'design_type'           => $designType,
            'schema_version'        => '2.0',
            'dna_json'              => $dna,
            'version'               => 1,
            'active_version_number' => 1,
            'status'                => VisualStyleStatus::Active->value,
            'is_enabled'            => true,
        ]);

        VisualStyleVersion::query()->create([
            'visual_style_id' => $style->id,
            'version_number'  => 1,
            'schema_version'  => '2.0',
            'design_type'     => $designType,
            'dna_json'        => $dna,
            'status'          => 'published',
            'published_at'    => now(),
        ]);

        return $style->fresh();
    }

    /**
     * CHỨC NĂNG: Tạo 1 chất liệu thành phần `VisualReference` kèm `VisualReferenceAnalysis` sẵn sàng.
     * INPUT : category, title, searchDescription, tags, rawDna, exclusions.
     * OUTPUT: VisualReference. SIDE EFFECT: ghi `visual_references` và `visual_reference_analyses`.
     *
     * @param  list<string>  $tags
     * @param  array<string, mixed>  $rawDna
     * @param  array<string, mixed>  $exclusions
     */
    private function createIngredient(
        string $category,
        string $title,
        ?string $searchDescription = 'Mô tả chất liệu kiểm thử',
        array $tags = ['chất liệu'],
        array $rawDna = [],
        array $exclusions = [],
    ): VisualReference {
        $ref = VisualReference::query()->create([
            'title'               => $title,
            'ingredient_category' => $category,
            'search_description'  => $searchDescription,
            'tags_json'           => $tags,
            'usage_scope'         => VisualReferenceUsageScope::LibraryShared->value,
            'allow_image_gen_ref' => false,
            'revision'            => 1,
            'status'              => VisualReference::STATUS_READY,
        ]);

        $dna = $rawDna !== [] ? $rawDna : ['style_summary' => $title];
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id'     => $ref->id,
            'reference_revision'      => 1,
            'schema_version'          => '2.0',
            'raw_dna_json'            => $dna,
            'section_states_json'     => [],
            'normalized_traits_json'  => $dna,
            'content_exclusions_json' => $exclusions,
            'confidence'              => 0.92,
            'model_name'              => 'test-vision-v1',
            'provider_key'            => 'fake',
            'prompt_version'          => 2,
            'is_stale'                => false,
        ]);

        return $ref->fresh();
    }
}
