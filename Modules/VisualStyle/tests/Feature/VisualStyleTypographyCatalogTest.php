<?php

namespace Modules\VisualStyle\Tests\Feature;

use Modules\VisualStyle\Ai\Presets\VisualStyleDnaAnalyzerPreset;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử danh mục DNA kiểu chữ (typography) mở rộng
 * cho chữ vẽ cách điệu, chuẩn hóa DNA V2, mô tả tự động và chỉ dẫn Agent.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_schema_v2_contains_custom_lettering_and_six_new_typography_fields():
 *   Kiểm tra `schemaV2()` có `custom_lettering`, đủ các trường typography mới
 *   (gồm `pictorial_elements`, `attached_ornaments`, `size_hierarchy`) đúng thứ tự,
 *   đúng kiểu/enum và mọi trường nằm trong `required` của object.
 * - test_normalize_dna_v2_keeps_valid_new_typography_fields_and_drops_invalid_enums():
 *   Kiểm tra `normalizeDnaV2()` giữ nguyên 6 trường mới hợp lệ và loại enum sai.
 * - test_auto_describe_custom_lettering_includes_label_and_decorative_strokes_under_limit():
 *   Kiểm tra `VisualIngredientAutoDescribeService::buildDescription('typography', ...)`
 *   hiển thị nhãn `Chữ vẽ / cách điệu riêng`, nội dung nét trang trí và <= 600 ký tự.
 * - test_auto_describe_legacy_typography_dna_keeps_legacy_order():
 *   Kiểm tra DNA cũ chỉ có các trường cũ vẫn sinh mô tả theo đúng thứ tự cũ.
 * - test_analyzer_preset_prompt_updates_tag_guidance_and_adds_ingredient_focus():
 *   Kiểm tra prompt mặc định của `VisualStyleDnaAnalyzerPreset` bỏ cụm ưu tiên
 *   `available_tags` và có nguyên tắc tập trung theo `ingredient_category`.
 * =====================================================================
 */
class VisualStyleTypographyCatalogTest extends TestCase
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `schemaV2()` có đủ 6 trường mới, `custom_lettering`
     *            trong `font_group` và mọi trường nằm trong `required`.
     * =====================================================================
     * INPUT : Không (đọc trực tiếp `VisualStyleDnaV2SchemaService::schemaV2()`).
     * OUTPUT: void; assertions về properties, enum, type, thứ tự và required.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_schema_v2_contains_custom_lettering_and_six_new_typography_fields(): void
    {
        $schema = VisualStyleDnaV2SchemaService::schemaV2();

        $this->assertSame('object', $schema['type']);
        $this->assertSame(array_keys($schema['properties']), $schema['required']);
        $this->assertFalse($schema['additionalProperties']);

        $typography = $schema['properties']['typography'];
        $props = $typography['properties'];

        $this->assertSame('object', $typography['type']);
        $this->assertFalse($typography['additionalProperties']);
        $this->assertSame(array_keys($props), $typography['required']);

        // font_group giữ toàn bộ giá trị cũ và bổ sung custom_lettering.
        $this->assertSame(['string', 'null'], $props['font_group']['type']);
        $this->assertContains('custom_lettering', $props['font_group']['enum']);
        $this->assertContains('handwritten', $props['font_group']['enum']);
        $this->assertContains('calligraphy', $props['font_group']['enum']);

        // Các trường mới đứng đúng thứ tự ngay sau font_group trước các trường cũ.
        $this->assertSame([
            'font_group',
            'pictorial_elements',
            'attached_ornaments',
            'decorative_strokes',
            'letter_effects',
            'line_arrangement',
            'size_hierarchy',
            'lettering_mood',
            'stroke_contrast',
            'diacritic_style',
            'weight',
            'letter_shape',
            'case_style',
            'letter_spacing',
            'path_style',
            'stroke_style',
        ], array_keys($props));

        foreach (['pictorial_elements', 'attached_ornaments', 'decorative_strokes', 'letter_effects', 'lettering_mood'] as $listField) {
            $this->assertSame(['array', 'null'], $props[$listField]['type']);
            $this->assertSame(['type' => 'string'], $props[$listField]['items']);
        }

        $this->assertSame(['string', 'null'], $props['size_hierarchy']['type']);
        $this->assertArrayNotHasKey('enum', $props['size_hierarchy']);

        $this->assertSame(['string', 'null'], $props['line_arrangement']['type']);
        $this->assertSame(['single_line', 'stacked', 'interlocked', 'shaped', null], $props['line_arrangement']['enum']);

        $this->assertSame(['string', 'null'], $props['stroke_contrast']['type']);
        $this->assertSame(['low', 'medium', 'high', null], $props['stroke_contrast']['enum']);

        $this->assertSame(['string', 'null'], $props['diacritic_style']['type']);
        $this->assertSame(['standard', 'stylized', null], $props['diacritic_style']['enum']);

        // Mô tả schema của tag_suggestions và category_suggestions không còn ép ưu tiên danh sách sẵn.
        $this->assertStringNotContainsString('ưu tiên chọn từ available_tags', (string) ($schema['properties']['tag_suggestions']['description'] ?? ''));
        $this->assertStringNotContainsString('ưu tiên chọn từ available_categories', (string) ($schema['properties']['category_suggestions']['description'] ?? ''));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `normalizeDnaV2()` giữ đúng 6 trường mới khi hợp lệ
     *            và loại bỏ các giá trị enum không hợp lệ.
     * =====================================================================
     * INPUT : Payload DNA thô gồm trường hợp hợp lệ và trường hợp sai enum.
     * OUTPUT: void; assertions dữ liệu sau chuẩn hóa và kết quả `validateDnaV2()`.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_normalize_dna_v2_keeps_valid_new_typography_fields_and_drops_invalid_enums(): void
    {
        $validRaw = [
            'typography' => [
                'font_group'         => 'custom_lettering',
                'decorative_strokes' => ['  nét ngang tạo mái cổng ', 'đuôi chữ lượn như ngọn lửa', '', 'đuôi chữ lượn như ngọn lửa'],
                'letter_effects'     => ['phát sáng viền', 'đổ bóng', 'giả kim loại'],
                'line_arrangement'   => 'interlocked',
                'lettering_mood'     => ['huyền bí', 'trang nghiêm'],
                'stroke_contrast'    => 'high',
                'diacritic_style'    => 'stylized',
                'weight'             => 'bold',
            ],
        ];

        $normalized = VisualStyleDnaV2SchemaService::normalizeDnaV2($validRaw);
        $typo = $normalized['typography'];

        $this->assertSame('custom_lettering', $typo['font_group']);
        $this->assertSame(['nét ngang tạo mái cổng', 'đuôi chữ lượn như ngọn lửa'], $typo['decorative_strokes']);
        $this->assertSame(['phát sáng viền', 'đổ bóng', 'giả kim loại'], $typo['letter_effects']);
        $this->assertSame('interlocked', $typo['line_arrangement']);
        $this->assertSame(['huyền bí', 'trang nghiêm'], $typo['lettering_mood']);
        $this->assertSame('high', $typo['stroke_contrast']);
        $this->assertSame('stylized', $typo['diacritic_style']);
        $this->assertSame('bold', $typo['weight']);
        $this->assertSame([], VisualStyleDnaV2SchemaService::validateDnaV2($normalized));

        // Enum sai phải bị loại bỏ khi chuẩn hóa.
        $invalidRaw = [
            'typography' => [
                'font_group'         => 'unknown_font_group',
                'decorative_strokes' => ['nét móc uốn lượn'],
                'line_arrangement'   => 'diagonal_invalid',
                'stroke_contrast'    => 'ultra_extreme',
                'diacritic_style'    => 'missing_diacritics',
            ],
        ];

        $cleaned = VisualStyleDnaV2SchemaService::normalizeDnaV2($invalidRaw);
        $cleanedTypo = $cleaned['typography'];

        $this->assertArrayNotHasKey('font_group', $cleanedTypo);
        $this->assertArrayNotHasKey('line_arrangement', $cleanedTypo);
        $this->assertArrayNotHasKey('stroke_contrast', $cleanedTypo);
        $this->assertArrayNotHasKey('diacritic_style', $cleanedTypo);
        $this->assertSame(['nét móc uốn lượn'], $cleanedTypo['decorative_strokes']);
        $this->assertSame([], VisualStyleDnaV2SchemaService::validateDnaV2($cleaned));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `VisualIngredientAutoDescribeService::buildDescription()`
     *            cho DNA chữ vẽ: có nhãn `Chữ vẽ / cách điệu riêng`, nội dung
     *            nét trang trí và độ dài không vượt quá 600 ký tự.
     * =====================================================================
     * INPUT : DNA kiểu chữ vẽ cách điệu (cả bản tiêu chuẩn và bản rất dài).
     * OUTPUT: void; assertions nội dung mô tả và giới hạn 600 ký tự.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_auto_describe_custom_lettering_includes_label_and_decorative_strokes_under_limit(): void
    {
        $service = new VisualIngredientAutoDescribeService();

        $dna = [
            'style_summary'  => 'Chữ tiêu đề vẽ cách điệu mang tinh thần cổ điển và nổi bật.',
            'section_states' => ['typography' => 'applicable'],
            'typography'     => [
                'font_group'         => 'custom_lettering',
                'decorative_strokes' => ['nét ngang tạo mái cổng', 'đuôi chữ lượn như ngọn lửa'],
                'letter_effects'     => ['phát sáng viền', 'đổ bóng', 'giả kim loại'],
                'line_arrangement'   => 'interlocked',
                'lettering_mood'     => ['huyền bí', 'trang nghiêm'],
                'stroke_contrast'    => 'high',
                'diacritic_style'    => 'stylized',
                'weight'             => 'heavy',
                'letter_shape'       => 'sharp',
            ],
        ];

        $description = $service->buildDescription('typography', $dna);

        $this->assertNotSame('', $description);
        $this->assertStringContainsString('Chữ vẽ / cách điệu riêng', $description);
        $this->assertStringContainsString('nét ngang tạo mái cổng', $description);
        $this->assertStringContainsString('đuôi chữ lượn như ngọn lửa', $description);
        $this->assertLessThanOrEqual(VisualIngredientAutoDescribeService::MAX_DESCRIPTION_CHARS, mb_strlen($description, 'UTF-8'));

        // Khi nội dung rất dài (> 600 ký tự), kết quả vẫn bị cắt <= 600 ký tự và vẫn giữ nhóm font + nét trang trí (đứng sau hiệu ứng, xếp dòng, cảm xúc).
        $longDna = [
            'style_summary'  => str_repeat('Phong cách chữ vẽ thủ công ấn tượng cho tiêu đề lễ hội. ', 4),
            'section_states' => ['typography' => 'applicable'],
            'typography'     => [
                'font_group'         => 'custom_lettering',
                'decorative_strokes' => ['nét ngang tạo mái cổng', 'đuôi chữ lượn như ngọn lửa'],
                'letter_effects'     => ['phát sáng viền ánh vàng kim', 'đổ bóng nổi khối nhiều lớp', 'chuyển màu rực rỡ', 'giả kim loại chạm khắc'],
                'line_arrangement'   => 'shaped',
                'lettering_mood'     => ['huyền bí', 'trang nghiêm', 'hoành tráng', 'cổ kính'],
                'stroke_contrast'    => 'high',
                'diacritic_style'    => 'stylized',
                'weight'             => 'heavy',
                'letter_shape'       => 'sharp',
                'case_style'         => 'uppercase',
                'letter_spacing'     => 'wide',
                'path_style'         => 'arc_up',
                'stroke_style'       => 'double_outline',
            ],
        ];

        $longDescription = $service->buildDescription('typography', $longDna);

        $this->assertLessThanOrEqual(600, mb_strlen($longDescription, 'UTF-8'));
        $this->assertStringContainsString('Chữ vẽ / cách điệu riêng', $longDescription);
        $this->assertStringContainsString('nét ngang tạo mái cổng', $longDescription);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra DNA kiểu chữ cũ (chỉ có các trường cũ) vẫn sinh mô tả
     *            theo đúng thứ tự trường cũ và không lẫn nhãn trường mới.
     * =====================================================================
     * INPUT : DNA cũ chỉ chứa 7 trường typography cũ.
     * OUTPUT: void; assertions vị trí xuất hiện tăng dần theo đúng thứ tự cũ.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_auto_describe_legacy_typography_dna_keeps_legacy_order(): void
    {
        $service = new VisualIngredientAutoDescribeService();

        $legacyDna = [
            'section_states' => ['typography' => 'applicable'],
            'typography'     => [
                'stroke_style'   => 'thick_sticker',
                'font_group'     => 'brush_script',
                'weight'         => 'bold',
                'letter_shape'   => 'organic',
                'case_style'     => 'title_case',
                'letter_spacing' => 'normal',
                'path_style'     => 'arc_up',
            ],
        ];

        $description = $service->buildDescription('typography', $legacyDna);

        $expectedOrderedFragments = [
            'Nhóm font chủ đạo Chữ cọ (Brush Script)',
            'Độ đậm nét Đậm (Bold)',
            'Hình dáng nét chữ Tự nhiên phóng khoáng',
            'Hoa / Thường Viết Hoa Đầu Từ',
            'Giãn chữ Bình thường',
            'Đường dẫn chữ Cong vòm lên',
            'Viền chữ Viền trắng dày kiểu sticker',
        ];

        $lastPos = -1;
        foreach ($expectedOrderedFragments as $fragment) {
            $pos = mb_strpos($description, $fragment, 0, 'UTF-8');
            $this->assertNotFalse($pos, "Thiếu cụm mô tả: {$fragment}");
            $this->assertGreaterThan($lastPos, $pos, "Sai thứ tự cụm mô tả: {$fragment}");
            $lastPos = $pos;
        }

        foreach (['Nét trang trí của chữ', 'Hiệu ứng chữ', 'Cách xếp dòng', 'Cảm xúc của chữ', 'Tương phản nét thanh đậm', 'Dấu tiếng Việt'] as $newLabel) {
            $this->assertStringNotContainsString($newLabel, $description);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra prompt mặc định của `VisualStyleDnaAnalyzerPreset`
     *            bỏ cụm ưu tiên chọn từ `available_tags` và bổ sung nguyên tắc
     *            tập trung theo `ingredient_category` / `ingredient_focus`.
     * =====================================================================
     * INPUT : Instance `VisualStyleDnaAnalyzerPreset`.
     * OUTPUT: void; assertions trên `definition()['system_prompt']`.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_analyzer_preset_prompt_updates_tag_guidance_and_adds_ingredient_focus(): void
    {
        $preset = new VisualStyleDnaAnalyzerPreset();
        $definition = $preset->definition();
        $prompt = (string) ($definition['system_prompt'] ?? '');

        $this->assertSame(VisualStyleDnaAnalyzerPreset::CODE, $preset->code());
        $this->assertStringNotContainsString('ưu tiên chọn từ `available_tags`', $prompt);
        $this->assertStringNotContainsString('ưu tiên chọn từ `available_categories`', $prompt);
        $this->assertStringContainsString('ingredient_category', $prompt);
        $this->assertStringContainsString('ingredient_focus', $prompt);
    }
}
