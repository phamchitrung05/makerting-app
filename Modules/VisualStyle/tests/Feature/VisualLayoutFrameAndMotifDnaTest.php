<?php

namespace Modules\VisualStyle\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\VisualStyle\DTOs\VisualStyleMixRequestDto;
use Modules\VisualStyle\DTOs\VisualStyleMixResultDto;
use Modules\VisualStyle\Enums\VisualReferenceUsageScope;
use Modules\VisualStyle\Enums\VisualStyleStatus;
use Modules\VisualStyle\Models\VisualReference;
use Modules\VisualStyle\Models\VisualReferenceAnalysis;
use Modules\VisualStyle\Models\VisualStyle;
use Modules\VisualStyle\Models\VisualStyleMix;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\Exploration\VisualExplorationPromptCompiler;
use Modules\VisualStyle\Services\Mixing\VisualStyleMixResolverService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra DNA riêng của khung và họa tiết từ danh mục đến prompt.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - reference(), mix(): lập dữ liệu và phối thử trên SQLite.
 * - test_layout_schema_and_bridge(), test_motif_schema_and_bridge(): kiểm tra hai danh mục.
 * - test_frame_follows_composition_in_both_orders(): kiểm tra quyền khung và khổ in.
 * - test_illustration_is_opt_in_and_protects_characters(): kiểm tra quyền minh họa.
 * - test_legacy_motifs_keep_old_traits_except_character(): kiểm tra ảnh cũ và quyền ảnh.
 * - test_four_exclusion_sources_filter_whole_phrases(): kiểm tra lệnh cấm và dấu tiếng Việt.
 * - test_last_motif_removes_layout_instructions(): kiểm tra prompt và tóm tắt.
 * - test_remove_character_with_contact_edit(): kiểm tra lệnh bỏ linh vật kèm sửa liên hệ.
 * - test_locked_snapshot_is_not_refiltered(): kiểm tra bản chốt cũ.
 * - test_new_exclusion_applies_to_locked_mix(): kiểm tra lệnh cấm mới sau khi chốt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DNA giả lập, nguồn ảnh và yêu cầu khách.
 * - OUTPUT: Xác nhận DNA, prompt và phiên bản lưu, không gọi dịch vụ ngoài.
 * =====================================================================
 */
class VisualLayoutFrameAndMotifDnaTest extends TestCase
{
    use RefreshDatabase;

    /** CHỨC NĂNG: Tạo ảnh thử. INPUT: Ngăn và DNA chung hoặc riêng. OUTPUT: Ảnh có phân tích mới nhất. */
    private function reference(string $category, array $raw, ?array $ingredient = null): VisualReference
    {
        $ref = VisualReference::query()->create([
            'ingredient_category' => $category,
            'usage_scope' => VisualReferenceUsageScope::LibraryShared->value,
            'status' => VisualReference::STATUS_READY,
        ]);
        VisualReferenceAnalysis::query()->create([
            'visual_reference_id' => $ref->id,
            'ingredient_category' => $category,
            'ingredient_dna_json' => $ingredient,
            'raw_dna_json' => $raw,
        ]);

        return $ref;
    }

    /** CHỨC NĂNG: Phối thử. INPUT: DNA Style và tham số yêu cầu. OUTPUT: Kết quả không lưu trừ khi chỉ định. */
    private function mix(array $base, array $options): VisualStyleMixResultDto
    {
        $style = VisualStyle::query()->create([
            'name' => 'Mẫu kiểm thử', 'design_type' => 'print_label', 'status' => VisualStyleStatus::Active->value,
            'is_enabled' => true, 'dna_json' => $base,
        ]);

        return app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            ...['caseId' => 'khung-hoa-tiet', 'styleId' => $style->id, 'persist' => false, ...$options],
        ));
    }

    /** CHỨC NĂNG: Kiểm tra khung. INPUT: Vị trí, danh sách quá dài và sai kiểu. OUTPUT: Đúng hai nhóm DNA. */
    public function test_layout_schema_and_bridge(): void
    {
        $schema = app(VisualIngredientDnaSchemaService::class);
        $fields = $schema->schema('layout_frame')['properties']['fields']['properties'];
        $composition = [
            'layout_mode' => 'grid', 'alignment' => 'center', 'symmetry' => 'near_symmetric',
            'title_position' => 'top', 'subject_position' => 'full_background', 'info_position' => 'none',
            'zone_plan' => 'Hai cột bằng nhau', 'negative_space' => 'generous',
        ];
        $frame = [
            'frame_style' => 'double_line', 'corner_style' => 'rounded', 'layout_split' => 'arch',
            'frame_details' => ['viền trong', 'viền ngoài', 'ngắt cạnh', 'nét chấm'],
        ];
        $this->assertSame([...array_keys($composition), ...array_keys($frame), 'frame_ratio'], array_keys($fields));
        $this->assertSame(['square', 'portrait', 'landscape', 'round', null], $fields['frame_ratio']['enum']);
        $this->assertNotContains('none', $fields['title_position']['enum']);
        $this->assertNotContains('full_background', $fields['info_position']['enum']);
        $input = $composition + $frame + ['frame_ratio' => 'portrait', 'palette_hex' => ['#CCCCCC']];
        $input['frame_details'] = [false, ' ', ' viền trong ', ...$frame['frame_details'], 'thừa'];
        $normalized = $schema->normalize('layout_frame', ['fields' => $input]);
        $this->assertSame($composition + $frame + ['frame_ratio' => 'portrait'], $normalized['fields']);
        $dna = app(VisualIngredientDnaBridge::class)->toCanonical('layout_frame', $normalized);
        $this->assertSame($composition, $dna['composition']);
        $this->assertSame($frame, $dna['environment']);
        $this->assertSame([], $schema->normalize('layout_frame', ['fields' => [
            'symmetry' => 'wrong', 'zone_plan' => [], 'frame_details' => 'viền', 'frame_ratio' => '40x70',
        ]])['fields']);
    }

    /** CHỨC NĂNG: Kiểm tra họa tiết. INPUT: Chủ đề và nét vẽ. OUTPUT: Danh sách sáu mục, không nhận tạo hình. */
    public function test_motif_schema_and_bridge(): void
    {
        $schema = app(VisualIngredientDnaSchemaService::class);
        $fields = $schema->schema('decoration_motif')['properties']['fields']['properties'];
        $themes = ['hoa sen', 'lá trà', 'mây', 'sao', 'sóng', 'chấm bi'];
        $decoration = ['density' => 'sparse', 'scale_ratio' => 'tiny', 'placement' => 'corners', 'repeat_mode' => 'border_repeat'];
        $drawing = [
            'technique' => 'line_art', 'stroke_width' => 'thin', 'stroke_variation' => 'tapered',
            'fill_style' => 'hatching', 'detail_level' => 'rich',
        ];
        $this->assertSame(['motif_themes', ...array_keys($decoration), ...array_keys($drawing)], array_keys($fields));
        $this->assertSame(['array', 'null'], $fields['motif_themes']['type']);
        $this->assertSame(['single', 'scattered', 'border_repeat', 'tile_pattern', 'mirrored', null], $fields['repeat_mode']['enum']);
        $input = ['motif_themes' => [null, '', ' hoa sen ', ...$themes, 'thừa'], 'stylization' => 'chibi', 'stroke_color' => '#EEEEEE'];
        $normalized = $schema->normalize('decoration_motif', ['fields' => $input + $decoration + $drawing]);
        $this->assertSame(['motif_themes' => $themes] + $decoration + $drawing, $normalized['fields']);
        $dna = app(VisualIngredientDnaBridge::class)->toCanonical('decoration_motif', $normalized);
        $this->assertSame(['motif_groups' => $themes] + $decoration, $dna['decoration']);
        $this->assertSame($drawing, $dna['illustration']);
        $this->assertSame([], $schema->normalize('decoration_motif', ['fields' => [
            'motif_themes' => 'hoa', 'repeat_mode' => 'x', 'stroke_width' => 2,
        ]])['fields']);
    }

    /** CHỨC NĂNG: Phối khung và nền. INPUT: Mẫu vuông, khổ in 40×70. OUTPUT: Viền đủ, prompt đúng khổ. */
    public function test_frame_follows_composition_in_both_orders(): void
    {
        $frame = [
            'frame_style' => 'double_line', 'corner_style' => 'rounded',
            'layout_split' => 'arch', 'frame_details' => ['nét đôi cách đều'],
        ];
        $ingredient = app(VisualIngredientDnaSchemaService::class)->normalize('layout_frame', [
            'fields' => $frame + ['frame_ratio' => 'square', 'layout_mode' => 'badge'],
        ]);
        $bridge = app(VisualIngredientDnaBridge::class);
        $raw = $bridge->toCanonical('layout_frame', $ingredient);
        $layout = $this->reference('layout_frame', $raw, $ingredient);
        $background = ['environment' => ['backdrop' => 'giấy dó', 'frame_details' => ['sai'], 'frame_style' => 'dashed']];
        $bg = $this->reference('background_texture', $background);
        $sources = ['composition' => $layout->id, 'environment' => $bg->id];
        $profile = ['width_mm' => 40, 'height_mm' => 70];
        foreach ([$sources, array_reverse($sources, true)] as $order) {
            $result = $this->mix([], ['dnaSources' => $order, 'printProfile' => $profile]);
            $this->assertSame(['backdrop' => 'giấy dó'] + $frame, $result->resolvedDna['environment']);
            $this->assertSame('badge', $result->resolvedDna['composition']['layout_mode']);
            $this->assertSame($profile, $result->promptPayload['print_profile']);
            $this->assertStringNotContainsString('frame_ratio', json_encode($result->resolvedDna));
            $prompt = app(VisualExplorationPromptCompiler::class)->compile($result->promptPayload, '', '4:7')['prompt'];
            $this->assertStringContainsString('width: 40 mm', $prompt);
            $this->assertStringContainsString('height: 70 mm', $prompt);
            $this->assertStringContainsString('nét đôi cách đều', $prompt);
            $this->assertStringNotContainsString('square', $prompt);
        }
        $this->assertSame(['backdrop' => 'giấy dó'] + $frame, $bridge->replaceFrameFields($background, $raw)['environment']);
    }

    /** CHỨC NĂNG: Mượn riêng hoặc cả hai nhóm. INPUT: Style có nhân vật. OUTPUT: Giữ tạo hình và tỷ lệ. */
    public function test_illustration_is_opt_in_and_protects_characters(): void
    {
        $protected = ['stylization' => 'chibi', 'head_body_ratio' => '1:2', 'stroke_color' => '#123456'];
        $base = ['illustration' => $protected + ['technique' => 'ink_wash', 'fill_style' => 'soft_gradient']];
        $ingredient = app(VisualIngredientDnaSchemaService::class)->normalize('decoration_motif', [
            'fields' => ['motif_themes' => ['lá trà'], 'technique' => 'woodcut', 'stroke_width' => 'bold'],
        ]);
        $raw = app(VisualIngredientDnaBridge::class)->toCanonical('decoration_motif', $ingredient);
        $raw['illustration'] += ['stylization' => 'realistic', 'head_body_ratio' => '1:8', 'stroke_color' => '#BBBBBB'];
        $ref = $this->reference('decoration_motif', $raw, $ingredient);
        $sources = ['decoration' => $ref->id];
        $result = $this->mix($base, ['dnaSources' => $sources]);
        $this->assertSame($base['illustration'], $result->resolvedDna['illustration']);
        $this->assertSame(['lá trà'], $result->resolvedDna['decoration']['motif_groups']);
        $sources['illustration'] = "ref:{$ref->id}";
        $both = $this->mix($base, ['dnaSources' => $sources]);
        $this->assertSame($protected + ['technique' => 'woodcut', 'stroke_width' => 'bold'], $both->resolvedDna['illustration']);
    }

    /** CHỨC NĂNG: Đọc ảnh cũ. INPUT: Trường nét đời cũ, không có DNA riêng. OUTPUT: Giữ nét, chặn ảnh thu hồi. */
    public function test_legacy_motifs_keep_old_traits_except_character(): void
    {
        $character = ['stylization' => 'chibi', 'head_body_ratio' => '1:2'];
        $base = ['illustration' => $character + ['shading' => 'cel']];
        $ref = $this->reference('decoration_motif', [
            'illustration' => ['line_style' => 'hand_inked', 'stylization' => 'realistic', 'head_body_ratio' => '1:8'],
            'decoration' => ['motif_groups' => ['mây']],
        ]);
        $options = ['dnaSources' => ['illustration' => ['reference_id' => $ref->id], 'decoration' => $ref->id]];
        $result = $this->mix($base, $options);
        $this->assertSame(['line_style' => 'hand_inked'] + $character, $result->resolvedDna['illustration']);
        $this->assertSame(['motif_groups' => ['mây']], $result->resolvedDna['decoration']);
        $ref->update(['status' => VisualReference::STATUS_REVOKED]);
        $this->assertSame($base['illustration'], $this->mix($base, $options)->resolvedDna['illustration']);
    }

    /** CHỨC NĂNG: Gộp bốn nguồn cấm. INPUT: NFC, NFD, từ gần giống. OUTPUT: Chỉ bỏ cụm trùng nguyên từ. */
    public function test_four_exclusion_sources_filter_whole_phrases(): void
    {
        $ref = $this->reference('decoration_motif', ['decoration' => [
            'excluded_motifs' => ["la\u{0301}"],
            'motif_groups' => ['HOA sen', 'viền hoa', 'hoả tiễn', 'khoa học', 'LÁ trà', 'lạ', 'linh vật mèo'],
            'allowed_motifs' => ['mascot', 'nhân vật nhỏ', 'hạt   mưa', 'bông tuyết'],
            'required_motifs' => ['hạt mưa', 'hoa', 'lá'],
            'density' => 'sparse', 'repeat_mode' => 'mirrored',
        ]]);
        $result = $this->mix(['decoration' => ['excluded_motifs' => ['hoa']]], [
            'dnaSources' => ['decoration' => $ref->id],
            'overrides' => ['decoration' => ['excluded_motifs' => ['Hạt mưa']]],
            'briefText' => 'Bỏ linh vật',
        ]);
        $deco = $result->resolvedDna['decoration'];
        $this->assertSame(['hoả tiễn', 'khoa học', 'lạ'], $deco['motif_groups']);
        $this->assertSame(['bông tuyết'], $deco['allowed_motifs']);
        $this->assertArrayNotHasKey('required_motifs', $deco);
        $this->assertSame('mirrored', $deco['repeat_mode']);
        foreach (['hoa', 'lá', 'Hạt mưa', 'nhân vật', 'linh vật', 'mascot'] as $term) {
            $this->assertContains($term, $deco['excluded_motifs']);
        }
        $this->assertSame($deco, $result->promptPayload['dna']['decoration']);
    }

    /** CHỨC NĂNG: Loại mục cuối. INPUT: Khách vừa yêu cầu vừa cấm. OUTPUT: Không sót chỉ dẫn bố trí. */
    public function test_last_motif_removes_layout_instructions(): void
    {
        $result = $this->mix(['decoration' => [
            'motif_groups' => ['hoa sen'], 'allowed_motifs' => ['viền hoa'],
            'density' => 'dense', 'scale_ratio' => 'large', 'placement' => 'corners', 'repeat_mode' => 'tile_pattern',
        ]], ['overrides' => ['decoration' => ['required_motifs' => ['hoa'], 'excluded_motifs' => ['hoa']]], 'persist' => true]);
        $this->assertSame(['excluded_motifs' => ['hoa']], $result->promptPayload['dna']['decoration']);
        $this->assertSame($result->resolvedDna['decoration'], VisualStyleMix::findOrFail($result->mixId)->resolved_dna_json['decoration']);
        $this->assertStringContainsString('loại toàn bộ họa tiết', implode(' ', $result->excludedSummary));
        $this->assertContains('decoration_motif_conflict', array_column($result->warnings, 'code'));
    }

    /** CHỨC NĂNG: Xử lý yêu cầu kèm sửa liên hệ. INPUT: Cờ bỏ nhân vật. OUTPUT: Lọc cả bản chưa khóa. */
    public function test_remove_character_with_contact_edit(): void
    {
        $this->mix(['decoration' => ['motif_groups' => ['linh vật mèo', 'mây']]], ['persist' => true]);
        $result = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: 'khung-hoa-tiet', briefText: 'Chỉ sửa địa chỉ', overrides: ['remove_character' => true], persist: false,
        ));
        $this->assertSame(['mây'], $result->resolvedDna['decoration']['motif_groups']);
    }

    /** CHỨC NĂNG: Giữ bản chốt. INPUT: Snapshot cũ còn xung đột. OUTPUT: Không tự lọc khi mở lại. */
    public function test_locked_snapshot_is_not_refiltered(): void
    {
        $original = $this->mix([], ['persist' => true, 'lockByUser' => true]);
        $snapshot = $original->resolvedDna;
        $snapshot['decoration'] = ['motif_groups' => ['hoa sen'], 'excluded_motifs' => ['hoa'], 'density' => 'dense'];
        VisualStyleMix::findOrFail($original->mixId)->update(['resolved_dna_json' => $snapshot]);
        $again = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
            caseId: 'khung-hoa-tiet', designType: $original->designType, persist: false,
        ));
        $this->assertSame($snapshot['decoration'], $again->resolvedDna['decoration']);
        $this->assertSame($snapshot, VisualStyleMix::findOrFail($original->mixId)->resolved_dna_json);
    }

    /** CHỨC NĂNG: Khách cấm thêm sau khi chốt. INPUT: Lệnh cấm mới trên bản đã khóa. OUTPUT: Họa tiết bị loại, phần còn lại giữ nguyên. */
    public function test_new_exclusion_applies_to_locked_mix(): void
    {
        $this->mix(['decoration' => ['motif_groups' => ['hoa sen', 'linh vật mèo', 'mây'], 'density' => 'dense']], ['persist' => true, 'lockByUser' => true]);
        $cases = [
            [['hoa sen', 'mây'], 'Giữ nguyên, chỉ sửa địa chỉ', ['remove_character' => true]],
            [['linh vật mèo', 'mây'], 'Cập nhật mẫu', ['decoration' => ['excluded_motifs' => ['hoa']]]],
        ];
        foreach ($cases as [$expected, $brief, $overrides]) {
            $decoration = app(VisualStyleMixResolverService::class)->resolve(new VisualStyleMixRequestDto(
                caseId: 'khung-hoa-tiet', designType: 'print_label', briefText: $brief, overrides: $overrides, persist: false,
            ))->resolvedDna['decoration'];
            $this->assertSame($expected, $decoration['motif_groups']);
            $this->assertSame('dense', $decoration['density']);
        }
    }
}
