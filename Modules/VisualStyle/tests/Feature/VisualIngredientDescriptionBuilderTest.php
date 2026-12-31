<?php

namespace Modules\VisualStyle\Tests\Feature;

use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientAutoDescribeService;
use Modules\VisualStyle\Services\Ingredients\VisualIngredientDescriptionBuilder;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử đơn vị/tích hợp thuần PHP (không DB) cho
 * `VisualIngredientDescriptionBuilder`: ưu tiên đặc điểm nổi bật nhóm
 * `typography`, cắt gọn theo từng ý nguyên vẹn <= 600 ký tự, lọc
 * `content_exclusions.sample_text`, cắt `style_summary` dài đúng ranh
 * giới từ và giữ nguyên thứ tự catalog ở ngăn `decoration_motif`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_typography_drops_whole_trailing_items_without_dangling_label_when_over_limit():
 *   Kiểm tra dữ liệu vượt 600 ký tự được cắt theo ý, kết thúc bằng `.` và
 *   ý cuối còn nguyên nhãn + giá trị.
 * - test_typography_prioritizes_letter_effects_and_mood_before_font_group_and_weight():
 *   Kiểm tra thứ tự ưu tiên của `typography` đặt `letter_effects` và
 *   `lettering_mood` trước `font_group`, `weight`.
 * - test_sample_text_exclusions_are_removed_from_description_and_tags():
 *   Kiểm tra cụm chữ trong `content_exclusions.sample_text` bị loại khỏi cả
 *   mô tả và danh sách thẻ sạch.
 * - test_style_summary_longer_than_limit_truncates_at_word_boundary():
 *   Kiểm tra `style_summary` > 600 ký tự được cắt đúng ranh giới từ.
 * - test_decoration_motif_keeps_catalog_field_order():
 *   Kiểm tra ngăn `decoration_motif` giữ đúng thứ tự trường theo catalog cũ.
 * =====================================================================
 */
class VisualIngredientDescriptionBuilderTest extends TestCase
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra DNA `typography` dài vượt 600 ký tự vẫn trả kết quả
     *            <= 600 ký tự, kết thúc bằng `.`, ý cuối còn nguyên giá trị và
     *            không để lại nhãn đứng trơ thiếu giá trị.
     * =====================================================================
     * INPUT : DNA nhóm `typography` đầy đủ các trường vượt quá 600 ký tự.
     * OUTPUT: void; assertions độ dài, dấu kết câu và tính nguyên vẹn từng ý.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_typography_drops_whole_trailing_items_without_dangling_label_when_over_limit(): void
    {
        $builder = new VisualIngredientDescriptionBuilder();
        $service = new VisualIngredientAutoDescribeService();

        $dna = [
            'style_summary'  => 'Chữ tiêu đề vẽ cách điệu nổi bật cho ấn phẩm lễ hội mang đậm nét thủ công truyền thống và sang trọng.',
            'section_states' => ['typography' => 'applicable'],
            'typography'     => [
                'pictorial_elements' => ['mái cổng cong ở trên cùng', 'đuôi nét tạo hình ngọn lửa uốn lượn'],
                'letter_effects'     => ['phát sáng viền ánh vàng kim', 'đổ bóng nổi khối nhiều lớp', 'giả kim loại chạm khắc'],
                'attached_ornaments' => ['ngôi sao bốn cánh dưới cùng', 'đốm lửa nhỏ đối xứng hai bên'],
                'line_arrangement'   => 'interlocked',
                'lettering_mood'     => ['huyền bí', 'trang nghiêm', 'hoành tráng', 'cổ kính'],
                'font_group'         => 'custom_lettering',
                'size_hierarchy'     => 'Chữ chính lớn nổi bật ở giữa, dòng phụ nhỏ đặt gọn bên dưới',
                'decorative_strokes' => ['nét ngang kéo dài tạo mái cổng', 'đuôi chữ uốn lượn như sóng'],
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

        $description = $builder->build(VisualIngredientCategory::Typography->value, $dna);

        $this->assertSame($description, $service->buildDescription(VisualIngredientCategory::Typography->value, $dna));
        $this->assertLessThanOrEqual(VisualIngredientDescriptionBuilder::MAX_DESCRIPTION_CHARS, mb_strlen($description, 'UTF-8'));
        $this->assertGreaterThan(450, mb_strlen($description, 'UTF-8'));
        $this->assertTrue(str_ends_with($description, '.'), "Mô tả phải kết thúc bằng dấu chấm: {$description}");

        $expectedItems = [
            'Hình ẩn trong chữ'        => 'Hình ẩn trong chữ mái cổng cong ở trên cùng, đuôi nét tạo hình ngọn lửa uốn lượn',
            'Hiệu ứng chữ'             => 'Hiệu ứng chữ phát sáng viền ánh vàng kim, đổ bóng nổi khối nhiều lớp, giả kim loại chạm khắc',
            'Chi tiết đi kèm chữ'      => 'Chi tiết đi kèm chữ ngôi sao bốn cánh dưới cùng, đốm lửa nhỏ đối xứng hai bên',
            'Cách xếp dòng'            => 'Cách xếp dòng Các dòng lồng vào nhau',
            'Cảm xúc của chữ'          => 'Cảm xúc của chữ huyền bí, trang nghiêm, hoành tráng, cổ kính',
            'Nhóm font chủ đạo'        => 'Nhóm font chủ đạo Chữ vẽ / cách điệu riêng',
            'Phân cấp cỡ chữ'          => 'Phân cấp cỡ chữ Chữ chính lớn nổi bật ở giữa, dòng phụ nhỏ đặt gọn bên dưới',
            'Nét trang trí của chữ'    => 'Nét trang trí của chữ nét ngang kéo dài tạo mái cổng, đuôi chữ uốn lượn như sóng',
            'Tương phản nét thanh đậm' => 'Tương phản nét thanh đậm Thanh đậm rõ',
            'Dấu tiếng Việt'           => 'Dấu tiếng Việt Dấu được cách điệu',
            'Độ đậm nét'               => 'Độ đậm nét Rất đậm',
            'Hình dáng nét chữ'        => 'Hình dáng nét chữ Góc cạnh sắc',
            'Hoa / Thường'             => 'Hoa / Thường CHỮ IN HOA',
            'Giãn chữ'                 => 'Giãn chữ Thoáng rộng',
            'Đường dẫn chữ'            => 'Đường dẫn chữ Cong vòm lên',
            'Viền chữ'                 => 'Viền chữ Viền đôi',
        ];

        foreach ($expectedItems as $label => $fullItem) {
            if (str_contains($description, $label)) {
                $this->assertStringContainsString($fullItem, $description, "Nhãn '{$label}' bị cắt cụt giá trị.");
            }
        }

        $withoutEndingDot = mb_substr($description, 0, mb_strlen($description, 'UTF-8') - 1, 'UTF-8');
        $endsWithCompleteItem = false;
        foreach ($expectedItems as $fullItem) {
            if (str_ends_with($withoutEndingDot, $fullItem)) {
                $endsWithCompleteItem = true;
                break;
            }
        }
        $this->assertTrue($endsWithCompleteItem, "Ý cuối của mô tả bị cắt giữa chừng: {$description}");
        $this->assertStringNotContainsString('Độ đậm nét', $description);
        $this->assertStringNotContainsString('Viền chữ', $description);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra nhóm `typography` đưa `letter_effects` và
     *            `lettering_mood` lên trước `font_group` và `weight`.
     * =====================================================================
     * INPUT : DNA `typography` đặt `weight` và `font_group` trước trong mảng vào.
     * OUTPUT: void; assertions vị trí xuất hiện tăng dần đúng thứ tự ưu tiên.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_typography_prioritizes_letter_effects_and_mood_before_font_group_and_weight(): void
    {
        $builder = new VisualIngredientDescriptionBuilder();

        $dna = [
            'section_states' => ['typography' => 'applicable'],
            'typography'     => [
                'weight'             => 'heavy',
                'font_group'         => 'custom_lettering',
                'decorative_strokes' => ['nét ngang tạo mái cổng'],
                'lettering_mood'     => ['huyền bí', 'trang nghiêm'],
                'line_arrangement'   => 'interlocked',
                'letter_effects'     => ['phát sáng viền', 'đổ bóng'],
            ],
        ];

        $description = $builder->build(VisualIngredientCategory::Typography->value, $dna);

        $orderedFragments = [
            'Hiệu ứng chữ phát sáng viền, đổ bóng',
            'Cách xếp dòng Các dòng lồng vào nhau',
            'Cảm xúc của chữ huyền bí, trang nghiêm',
            'Nét trang trí của chữ nét ngang tạo mái cổng',
            'Nhóm font chủ đạo Chữ vẽ / cách điệu riêng',
            'Độ đậm nét Rất đậm',
        ];

        $lastPos = -1;
        foreach ($orderedFragments as $fragment) {
            $pos = mb_strpos($description, $fragment, 0, 'UTF-8');
            $this->assertNotFalse($pos, "Thiếu cụm mô tả: {$fragment}");
            $this->assertGreaterThan($lastPos, $pos, "Sai thứ tự ưu tiên ở cụm: {$fragment}");
            $lastPos = $pos;
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra cụm chữ mẫu trong `content_exclusions.sample_text`
     *            bị loại bỏ hoàn toàn khỏi cả mô tả và thẻ gợi ý sạch.
     * =====================================================================
     * INPUT : DNA `typography` có `content_exclusions.sample_text` xuất hiện
     *         trong `style_summary`, trường DNA và `tag_suggestions`.
     * OUTPUT: void; assertions không còn cụm chữ mẫu trong mô tả và thẻ.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_sample_text_exclusions_are_removed_from_description_and_tags(): void
    {
        $builder = new VisualIngredientDescriptionBuilder();

        $dna = [
            'style_summary'      => 'Chữ vẽ tiêu đề lễ hội cho cụm Đêm Hội Trăng Rằm mang sắc thái cổ điển.',
            'section_states'     => ['typography' => 'applicable'],
            'typography'         => [
                'letter_effects'     => ['phát sáng viền vàng', 'ánh kim Siêu Sale 50%'],
                'decorative_strokes' => ['nét lượn quanh Đêm Hội Trăng Rằm'],
                'font_group'         => 'custom_lettering',
            ],
            'tag_suggestions'    => ['Chữ vẽ lễ hội', 'Đêm Hội Trăng Rằm', 'Siêu Sale 50%', 'Thư pháp hiện đại'],
            'content_exclusions' => [
                'sample_text' => ['Đêm Hội Trăng Rằm', 'Siêu Sale 50%'],
            ],
        ];

        $description = $builder->build(VisualIngredientCategory::Typography->value, $dna);
        $tags = $builder->cleanTags($dna);

        $this->assertStringNotContainsString('Đêm Hội Trăng Rằm', $description);
        $this->assertStringNotContainsString('Siêu Sale 50%', $description);
        $this->assertStringContainsString('Chữ vẽ / cách điệu riêng', $description);

        $this->assertSame(['Chữ vẽ lễ hội', 'Thư pháp hiện đại'], $tags);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra khi riêng `style_summary` dài hơn 600 ký tự thì
     *            kết quả được cắt đúng ranh giới từ tiếng Việt và <= 600 ký tự.
     * =====================================================================
     * INPUT : DNA có `style_summary` dài hơn 600 ký tự kèm trường `typography`.
     * OUTPUT: void; assertions độ dài và mọi từ trong kết quả còn nguyên vẹn.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_style_summary_longer_than_limit_truncates_at_word_boundary(): void
    {
        $builder = new VisualIngredientDescriptionBuilder();

        $vocab = ['Phong', 'cách', 'chữ', 'vẽ', 'thủ', 'công', 'nổi', 'bật', 'cổ', 'điển'];
        $longSummary = trim(str_repeat(implode(' ', $vocab) . ' ', 18));

        $result = $builder->build(VisualIngredientCategory::Typography->value, [
            'style_summary'  => $longSummary,
            'section_states' => ['typography' => 'applicable'],
            'typography'     => [
                'letter_effects' => ['phát sáng viền'],
                'font_group'     => 'custom_lettering',
                'weight'         => 'bold',
            ],
        ]);

        $this->assertLessThanOrEqual(VisualIngredientDescriptionBuilder::MAX_DESCRIPTION_CHARS, mb_strlen($result, 'UTF-8'));
        $this->assertGreaterThan(550, mb_strlen($result, 'UTF-8'));

        $words = preg_split('/\s+/u', trim($result, " .")) ?: [];
        $this->assertNotEmpty($words);
        foreach ($words as $word) {
            $cleanWord = trim($word, '.,;:()');
            if ($cleanWord !== '') {
                $this->assertContains($cleanWord, $vocab, "Từ '{$cleanWord}' bị cắt giữa chừng.");
            }
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra ngăn `decoration_motif` giữ nguyên thứ tự trường
     *            theo catalog `dna_v2.php` (không chịu ảnh hưởng `FIELD_PRIORITY`).
     * =====================================================================
     * INPUT : DNA nhóm `decoration` có thứ tự khóa đảo ngược trong mảng vào.
     * OUTPUT: void; assertions thứ tự xuất hiện đúng catalog và bỏ trường cấm.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_decoration_motif_keeps_catalog_field_order(): void
    {
        $builder = new VisualIngredientDescriptionBuilder();

        $dna = [
            'section_states' => ['decoration' => 'applicable'],
            'decoration'     => [
                'disable_all'     => false,
                'excluded_motifs' => ['trái tim'],
                'required_motifs' => ['hoa mai'],
                'motif_groups'    => ['hoa sen', 'lá trà'],
                'placement'       => 'corners',
                'scale_ratio'     => 'small',
                'density'         => 'sparse',
            ],
        ];

        $description = $builder->build(VisualIngredientCategory::DecorationMotif->value, $dna);

        $this->assertStringStartsWith('Họa tiết & trang trí:', $description);
        $this->assertTrue(str_ends_with($description, '.'));
        $this->assertStringNotContainsString('trái tim', $description);

        $expectedOrder = [
            'Mật độ họa tiết Thưa thoáng',
            'Tỷ lệ kích thước họa tiết Nhỏ',
            'Vị trí đặt họa tiết Bốn góc',
            'Nhóm họa tiết hoa sen, lá trà',
            'Họa tiết bắt buộc hoa mai',
        ];

        $lastPos = -1;
        foreach ($expectedOrder as $fragment) {
            $pos = mb_strpos($description, $fragment, 0, 'UTF-8');
            $this->assertNotFalse($pos, "Thiếu cụm họa tiết: {$fragment}");
            $this->assertGreaterThan($lastPos, $pos, "Sai thứ tự catalog ở cụm: {$fragment}");
            $lastPos = $pos;
        }
    }
}
