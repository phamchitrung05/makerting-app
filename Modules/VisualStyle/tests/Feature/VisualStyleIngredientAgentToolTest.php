<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\VisualStyle\Ai\Tools\ResolveVisualStyleMixTool;
use Modules\VisualStyle\Ai\Tools\SearchVisualStyleTool;
use Modules\VisualStyle\Enums\VisualDesignType;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceSource;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Services\VisualReferenceService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử Task 4.2 — Tích hợp Kho Chất liệu vào AI Agent
 * Thiết kế (`visual_style.search` trả `matched_ingredients` -> `visual_style.resolve_mix`
 * phối trộn `dna_sources` với Style nội bộ).
 * =====================================================================
 */
class VisualStyleIngredientAgentToolTest extends TestCase
{
    use RefreshDatabase;

    public function test_search_tool_returns_matched_ingredients_and_resolve_mix_merges_them_safely(): void
    {
        // 1. Tạo 1 VisualStyle gốc của xưởng (Tem tối giản chưa có hoa lá màu nước)
        $baseStyle = VisualStyle::query()->create([
            'name'           => 'Tem Nhãn Tối Giản Nền Kem',
            'description'    => 'Tem nhãn phẳng 2D nền kem khung viền đơn sạch cho đồ uống và trà sữa',
            'design_type'    => VisualDesignType::PrintLabel->value,
            'schema_version' => '2.0',
            'dna_json'       => [
                'composition'  => ['layout_mode' => 'centered', 'alignment' => 'center'],
                'environment'  => ['background_type' => 'solid', 'frame_style' => 'thin_line'],
                'color_mood'   => ['palette_hex' => ['#F6EFE2', '#222222'], 'mood_group' => 'minimal'],
                'typography'   => ['font_group' => 'clean_sans', 'weight' => 'bold'],
                'decoration'   => ['density' => 'none', 'motif_groups' => []],
                'style_summary'=> 'Tem nhãn phẳng 2D tối giản nền kem khung viền đơn',
            ],
            'status'         => VisualStyleStatus::Active->value,
            'is_enabled'     => true,
        ]);

        // 2. Tạo 2 chất liệu Pinterest đã giải mã trong Kho (1 Họa tiết hoa lá màu nước + 1 Kiểu chữ thư pháp)
        /** @var VisualReferenceService $refService */
        $refService = app(VisualReferenceService::class);

        $floralIngredient = $refService->createReference([
            'title'               => 'Họa tiết hoa cúc lá trà màu nước dễ thương',
            'ingredient_category' => VisualIngredientCategory::DecorationMotif->value,
            'source_type'         => VisualReferenceSource::Pinterest->value,
            'tags'                => ['hoa cúc', 'lá trà', 'floral', 'dễ thương'],
            'status'              => VisualReference::STATUS_READY,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $floralIngredient->id,
            'reference_revision'  => 1,
            'schema_version'      => '2.0',
            'raw_dna_json'        => [
                'decoration'    => [
                    'density'        => 'sparse',
                    'placement'      => 'corners',
                    'motif_groups'   => ['floral', 'leaves'],
                    'allowed_motifs' => ['hoa cúc nhỏ', 'lá trà non'],
                ],
                'style_summary' => 'Họa tiết hoa cúc nhỏ và lá trà màu nước đặt góc tem',
            ],
        ]);

        $typoIngredient = $refService->createReference([
            'title'               => 'Kiểu chữ thư pháp cọ mềm Việt Nam',
            'ingredient_category' => VisualIngredientCategory::Typography->value,
            'source_type'         => VisualReferenceSource::Pinterest->value,
            'tags'                => ['thư pháp', 'calligraphy', 'chữ cọ'],
            'status'              => VisualReference::STATUS_READY,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $typoIngredient->id,
            'reference_revision'  => 1,
            'schema_version'      => '2.0',
            'raw_dna_json'        => [
                'typography'    => [
                    'font_group'   => 'calligraphy',
                    'weight'       => 'medium',
                    'letter_shape' => 'organic',
                ],
                'style_summary' => 'Chữ thư pháp nét cọ mềm mại truyền thống',
            ],
        ]);

        $ctx = new AgentExecutionContext(userId: null);

        // 3. Agent gọi `visual_style.search` với brief yêu cầu tem nền kem + chữ thư pháp + hoa cúc lá trà
        /** @var SearchVisualStyleTool $searchTool */
        $searchTool = app(SearchVisualStyleTool::class);
        $searchJson = $searchTool->executeSearch([
            'case_id'     => 'agent-ing-case-01',
            'design_type' => 'print_label',
            'query_text'  => 'Tem nhãn phẳng nền kem cho trà thảo mộc, dùng chữ thư pháp cọ mềm và thêm họa tiết hoa cúc lá trà ở góc',
        ], $ctx);

        $searchPayload = json_decode($searchJson, true);
        $this->assertTrue($searchPayload['ok']);
        $this->assertNotEmpty($searchPayload['matched_ingredients']);

        $bySection = collect($searchPayload['matched_ingredients'])->keyBy('recommended_dna_section');
        $this->assertSame("ref:{$floralIngredient->id}", $bySection['decoration']['dna_source_token'] ?? null);
        $this->assertSame("ref:{$typoIngredient->id}", $bySection['typography']['dna_source_token'] ?? null);

        // 4. Agent truyền `dna_source_token` từ `matched_ingredients` sang `visual_style.resolve_mix`
        /** @var ResolveVisualStyleMixTool $mixTool */
        $mixTool = app(ResolveVisualStyleMixTool::class);
        $mixJson = $mixTool->executeResolveMix([
            'case_id'          => 'agent-ing-case-01',
            'style_id'         => $baseStyle->id,
            'design_type'      => 'print_label',
            'brief_text'       => 'Tem trà thảo mộc AN NHIÊN 0912 345 678',
            'dna_sources_json' => json_encode([
                'decoration' => $bySection['decoration']['dna_source_token'],
                'typography' => $bySection['typography']['dna_source_token'],
            ]),
        ], $ctx);

        $mixPayload = json_decode($mixJson, true);
        $this->assertTrue($mixPayload['ok']);
        $dna = $mixPayload['prompt_payload']['dna'];

        $this->assertSame('calligraphy', $dna['typography']['font_group']);
        $this->assertSame(['floral', 'leaves'], $dna['decoration']['motif_groups']);
        // Chất liệu Pinterest có `allow_image_gen_ref = false` -> chỉ nạp DNA, KHÔNG đính kèm file gốc vào allowed_reference_ids!
        $this->assertEmpty($mixPayload['prompt_payload']['allowed_reference_ids']);
    }
}
