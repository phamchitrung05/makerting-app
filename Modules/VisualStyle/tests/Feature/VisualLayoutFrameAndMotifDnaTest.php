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
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaPresenter;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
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
 * - test_zone_plan_preserves_460_characters_and_caps_at_500(): giới hạn riêng của bố trí ruột.
 * - test_text_limits_fall_back_for_invalid_metadata(): giữ trần text mặc định khi metadata lỗi.
 * - test_layout_thinking_survives_mix_and_presenter(): giữ tư duy bố cục qua phối và nhãn hiển thị.
 * - test_legacy_layout_without_thinking_fields_still_works(): giữ tương thích DNA cũ.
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

    /** CHỨC NĂNG: Kiểm tra vỏ khung và 17 mã bố cục ruột. INPUT: Enum, danh sách quá dài và sai kiểu. OUTPUT: Schema strict và cầu nối giữ đủ hai nhóm DNA. */
    public function test_layout_schema_and_bridge(): void
    {
        $schema = app(VisualIngredientDnaSchemaService::class);
        $fieldSchema = $schema->schema('layout_frame')['properties']['fields'];
        $fields = $fieldSchema['properties'];
        $composition = [
            'layout_mode' => 'grid', 'primary_pattern' => 'C10', 'secondary_pattern' => 'C03',
            'alignment' => 'center', 'symmetry' => 'near_symmetric',
            'title_position' => 'top', 'subject_position' => 'full_background', 'info_position' => 'none',
            'zone_plan' => 'Hai cột bằng nhau', 'negative_space' => 'generous',
            'focal_role' => 'product_name',
            'hierarchy' => ['product_name', 'brand', 'hero_artwork', 'slogan', 'info', 'hotline'],
            'text_density' => 'moderate', 'image_text_relation' => 'separate_zones',
        ];
        $frame = [
            'frame_style' => 'double_line', 'corner_style' => 'rounded', 'layout_split' => 'arch',
            'frame_details' => ['viền trong', 'viền ngoài', 'ngắt cạnh', 'nét chấm'],
        ];
        $this->assertSame([...array_keys($composition), ...array_keys($frame), 'frame_ratio'], array_keys($fields));
        $this->assertSame(array_keys($fields), $fieldSchema['required']);
        $this->assertFalse($fieldSchema['additionalProperties']);
        $patternCodes = array_map(static fn (int $number): string => sprintf('C%02d', $number), range(1, 17));
        $catalog = config('visualstyle.composition_patterns');
        $this->assertSame($patternCodes, array_keys($catalog));
        foreach ($catalog as $code => $pattern) {
            $this->assertSame(['label', 'when_to_use', 'prompt_directive', 'adaptation'], array_keys($pattern));
            $this->assertStringStartsWith($code.' · ', $pattern['label']);
            foreach ($pattern as $text) {
                $this->assertIsString($text);
                $this->assertNotSame('', trim($text));
            }
        }
        foreach (['primary_pattern', 'secondary_pattern'] as $key) {
            $this->assertSame([...$patternCodes, null], $fields[$key]['enum']);
            $this->assertSame(['string', 'null'], $fields[$key]['type']);
            $this->assertSame(array_column($catalog, 'label'), array_values($schema->fields('layout_frame')[$key]['value_labels']));
        }
        $this->assertSame(['brand', 'product_name', 'hero_artwork', 'slogan', null], $fields['focal_role']['enum']);
        $this->assertSame(['minimal', 'moderate', 'dense', null], $fields['text_density']['enum']);
        $this->assertSame([
            'separate_zones', 'framed_badge', 'curved_around', 'overlapping_frame', 'text_over_clean_area', null,
        ], $fields['image_text_relation']['enum']);
        $this->assertSame(['array', 'null'], $fields['hierarchy']['type']);
        $this->assertSame(['type' => 'string'], $fields['hierarchy']['items']);
        $v2Fields = VisualStyleDnaV2SchemaService::schemaV2()['properties']['composition']['properties'];
        foreach (['primary_pattern', 'secondary_pattern', 'focal_role', 'text_density', 'image_text_relation'] as $key) {
            $this->assertSame($fields[$key]['enum'], $v2Fields[$key]['enum']);
        }
        $this->assertSame($fields['hierarchy']['type'], $v2Fields['hierarchy']['type']);
        $this->assertSame(['square', 'portrait', 'landscape', 'round', null], $fields['frame_ratio']['enum']);
        $this->assertNotContains('none', $fields['title_position']['enum']);
        $this->assertNotContains('full_background', $fields['info_position']['enum']);
        $input = $composition + $frame + ['frame_ratio' => 'portrait', 'palette_hex' => ['#CCCCCC']];
        $input['frame_details'] = [false, ' ', ' viền trong ', ...$frame['frame_details'], 'thừa'];
        $input['hierarchy'] = [null, false, 42, [], ' ', ' product_name ', ...$composition['hierarchy'], 'extra'];
        $normalized = $schema->normalize('layout_frame', ['fields' => $input]);
        $this->assertSame($composition + $frame + ['frame_ratio' => 'portrait'], $normalized['fields']);
        $dna = app(VisualIngredientDnaBridge::class)->toCanonical('layout_frame', $normalized);
        $this->assertSame($composition, $dna['composition']);
        $this->assertSame($frame, $dna['environment']);
        $this->assertSame([], $schema->normalize('layout_frame', ['fields' => [
            'symmetry' => 'wrong', 'zone_plan' => [], 'frame_details' => 'viền', 'frame_ratio' => '40x70',
            'primary_pattern' => 'C18', 'secondary_pattern' => 'c01',
            'focal_role' => 'unknown', 'hierarchy' => 'product_name',
            'text_density' => 'crowded', 'image_text_relation' => 'unknown',
        ]])['fields']);
        $this->assertSame([], $schema->normalize('layout_frame', ['fields' => [
            'focal_role' => [], 'hierarchy' => [null, false, 42, [], ' '],
            'primary_pattern' => [], 'secondary_pattern' => null,
            'text_density' => false, 'image_text_relation' => 42,
        ]])['fields']);
    }

    /**
     * CHỨC NĂNG: Giữ đủ bố trí ruột 460 ký tự, cắt đúng 500 và giữ trần 300 cho text khác.
     * INPUT: Ba câu đủ bốn ý, chuỗi UTF-8 500/600 ký tự và trường text mặc định giả lập.
     * OUTPUT: DNA chuẩn hóa và cầu nối không cắt zone_plan ở 300 ký tự.
     */
    public function test_zone_plan_preserves_460_characters_and_caps_at_500(): void
    {
        $zonePlan = 'Hình chính chiếm 40% diện tích, brand 10% ở đầu theo hàng ngang, product_name 25% giữa bên trái xếp dọc, slogan 10% uốn cong sát hình và info 5% chia hai cột ở chân. '
            .'Cỡ chữ chính lớn gấp 2,2 lần chữ phụ và 3,3 lần thông tin liên hệ, giữ cùng trục đọc từ trên xuống. '
            .'Nền phủ liền nối các khối, không kẻ viền đóng hộp cứng; chi tiết overlapping nhẹ với hình, chữ ôm contour và 10% khoảng thở nằm quanh tiêu đề, giữa các cụm chữ để dấu tiếng Việt luôn thoáng, rõ.';
        $this->assertSame(460, mb_strlen($zonePlan, 'UTF-8'));
        config(['visualstyle.ingredient_dna.layout_frame.fields.other_text' => ['type' => 'text']]);
        $schema = app(VisualIngredientDnaSchemaService::class);
        foreach ([460, 500, 600] as $length) {
            $input = $zonePlan.str_repeat('đ', $length - 460);
            $normalized = $schema->normalize('layout_frame', ['fields' => ['zone_plan' => $input, 'other_text' => $input]]);
            $this->assertSame(mb_substr($input, 0, 500, 'UTF-8'), $normalized['fields']['zone_plan']);
            $this->assertSame(min($length, 500), mb_strlen($normalized['fields']['zone_plan'], 'UTF-8'));
            $this->assertSame(mb_substr($input, 0, 300, 'UTF-8'), $normalized['fields']['other_text']);
            $canonical = app(VisualIngredientDnaBridge::class)->toCanonical('layout_frame', $normalized);
            $this->assertSame($normalized['fields']['zone_plan'], $canonical['composition']['zone_plan']);
        }
    }

    /**
     * CHỨC NĂNG: Chỉ chấp nhận max_chars là số nguyên dương.
     * INPUT: Metadata thiếu hoặc sai kiểu, số âm/không và giới hạn hợp lệ.
     * OUTPUT: Text mặc định cắt 300 ký tự; giới hạn riêng hợp lệ được áp dụng.
     */
    public function test_text_limits_fall_back_for_invalid_metadata(): void
    {
        $text = str_repeat('ế', 600);
        foreach ([null, 0, -1, '500', 500.0, false, [], 40, 500] as $maxChars) {
            config(['visualstyle.ingredient_dna.text_limits.fields.note' => ['type' => 'text', 'max_chars' => $maxChars]]);
            $fields = app(VisualIngredientDnaSchemaService::class)->normalize('text_limits', ['fields' => ['note' => $text]])['fields'];
            $expectedLength = is_int($maxChars) && $maxChars > 0 ? $maxChars : 300;
            $this->assertSame(str_repeat('ế', $expectedLength), $fields['note']);
        }
    }

    /**
     * CHỨC NĂNG: Giữ đủ tư duy bố cục qua cầu nối, phối trộn và hiển thị DNA riêng/chung.
     * INPUT : Ngăn khung có bốn trường mới và Style có bố cục khác.
     * OUTPUT: DNA và prompt ưu tiên ngăn khung; nhãn tiếng Việt và thứ tự danh sách giữ nguyên.
     */
    public function test_layout_thinking_survives_mix_and_presenter(): void
    {
        $thinking = [
            'focal_role' => 'product_name',
            'hierarchy' => ['product_name', 'hero_artwork', 'brand', 'hotline'],
            'text_density' => 'moderate',
            'image_text_relation' => 'framed_badge',
        ];
        $ingredient = app(VisualIngredientDnaSchemaService::class)->normalize('layout_frame', ['fields' => $thinking]);
        $raw = app(VisualIngredientDnaBridge::class)->toCanonical('layout_frame', $ingredient);
        $ref = $this->reference('layout_frame', $raw, $ingredient);
        $result = $this->mix(['composition' => [
            'focal_role' => 'brand', 'hierarchy' => ['brand'],
            'text_density' => 'minimal', 'image_text_relation' => 'separate_zones',
        ]], ['dnaSources' => ['composition' => $ref->id]]);
        $this->assertSame($thinking, $result->resolvedDna['composition']);
        $this->assertSame($thinking, $result->promptPayload['dna']['composition']);
        $this->assertSame([], VisualStyleDnaV2SchemaService::validateDnaV2($raw));

        $presenter = app(VisualIngredientDnaPresenter::class);
        foreach (['ingredient' => $ingredient, 'general' => null] as $source => $data) {
            $view = $presenter->present('layout_frame', $raw, $data);
            $this->assertSame($source, $view['source']);
            $items = array_column($view['groups'][0]['items'], null, 'key');
            $this->assertSame('Điểm nhấn ưu tiên', $items['focal_role']['label']);
            $this->assertSame(['Tên món / sản phẩm'], $items['focal_role']['values']);
            $this->assertSame('Thứ bậc nội dung', $items['hierarchy']['label']);
            $this->assertSame($thinking['hierarchy'], $items['hierarchy']['values']);
            $this->assertSame('Mật độ chữ phù hợp', $items['text_density']['label']);
            $this->assertSame(['Chữ vừa phải (3–4 khối thông tin)'], $items['text_density']['values']);
            $this->assertSame('Quan hệ hình và chữ', $items['image_text_relation']['label']);
            $this->assertSame(['Gom gọn trong khung / huy hiệu'], $items['image_text_relation']['values']);
        }
    }

    /**
     * CHỨC NĂNG: Đọc DNA cũ không có bốn trường tư duy bố cục.
     * INPUT : DNA riêng đời cũ hoặc chỉ DNA chung, cùng Style cũ.
     * OUTPUT: Chuẩn hóa, phối, prompt và presenter giữ dữ liệu cũ, không tự thêm trường mới.
     */
    public function test_legacy_layout_without_thinking_fields_still_works(): void
    {
        $legacy = ['layout_mode' => 'badge', 'alignment' => 'center'];
        $schema = app(VisualIngredientDnaSchemaService::class);
        $ingredient = $schema->normalize('layout_frame', ['fields' => $legacy]);
        $this->assertSame($legacy, $ingredient['fields']);
        $raw = app(VisualIngredientDnaBridge::class)->toCanonical('layout_frame', $ingredient);
        $this->assertSame($legacy, $raw['composition']);
        $this->assertSame([], VisualStyleDnaV2SchemaService::validateDnaV2($raw));
        $base = $this->mix($raw, []);
        $this->assertSame($legacy, $base->resolvedDna['composition']);
        $this->assertSame($legacy, $base->promptPayload['dna']['composition']);

        foreach (['ingredient' => $ingredient, 'general' => null] as $source => $data) {
            $ref = $this->reference('layout_frame', $raw, $data);
            $result = $this->mix([], ['dnaSources' => ['composition' => $ref->id]]);
            $this->assertSame($legacy, $result->resolvedDna['composition']);
            $this->assertSame($legacy, $result->promptPayload['dna']['composition']);
            $view = app(VisualIngredientDnaPresenter::class)->present('layout_frame', $raw, $data);
            $this->assertSame($source, $view['source']);
            $items = $view['groups'][0]['items'];
            $this->assertSame(array_keys($legacy), array_column($items, 'key'));
            $this->assertSame([['Huy hiệu / Nhãn tròn'], ['Căn giữa']], array_column($items, 'values'));
        }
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
