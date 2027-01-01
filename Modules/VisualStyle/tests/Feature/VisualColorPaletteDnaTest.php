<?php

namespace Modules\VisualStyle\Tests\Feature;

use InvalidArgumentException;
use Modules\VisualStyle\Enums\VisualColorHarmony;
use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Services\Dna\VisualColorPaletteDnaBuilder;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaAnalyzerService;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaBridge;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaPresenter;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra DNA bảng màu từ danh mục đến nhóm màu chuẩn.
 * =====================================================================
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_measured_catalog(): Kiểm tra danh mục.
 * - test_harmony_stays_in_palette(): Kiểm tra kiểu phối và mô tả tìm kiếm.
 * - test_build_bridge_and_present(): Kiểm tra toàn luồng.
 * - test_normalize_invalid_data(): Kiểm tra bộ lọc.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu bảng màu giả lập.
 * - OUTPUT: Kết quả đối chiếu của PHPUnit.
 * =====================================================================
 */
class VisualColorPaletteDnaTest extends TestCase
{
    /** Kiểm tra danh mục. Input: Ngăn bảng màu. Output: Đủ ánh xạ và không tạo schema gửi AI. */
    public function test_measured_catalog(): void
    {
        $schema = app(VisualIngredientDnaSchemaService::class);
        $this->assertTrue($schema->supports('color_palette'));
        $this->assertTrue($schema->isMeasured('color_palette'));
        $this->assertFalse($schema->isMeasured(null));
        $this->assertFalse(app(VisualIngredientDnaAnalyzerService::class)->supports(VisualIngredientCategory::ColorPalette));
        $target = VisualStyleDnaV2SchemaService::fieldCatalogV2()['color_mood']['fields'];
        $fields = $schema->fields('color_palette');
        $this->assertCount(7, $fields);
        $this->assertSame('1.0', $schema->catalog('color_palette')['schema_version']);
        $this->assertSame('enum', $fields['harmony']['type']);
        $this->assertNotEmpty($fields['harmony']['label']);
        $this->assertNotEmpty($fields['harmony']['hint']);
        $this->assertNull($fields['harmony']['maps_to']);
        $this->assertSame(array_column(VisualColorHarmony::cases(), 'value'), $fields['harmony']['values']);
        foreach (VisualColorHarmony::cases() as $type) {
            $this->assertSame($type->label(), $fields['harmony']['value_labels'][$type->value]);
        }
        unset($fields['harmony']);
        $this->assertCount(6, $fields);
        foreach ($fields as $key => $meta) {
            $this->assertSame("color_mood.$key", $meta['maps_to']);
            $this->assertNotEmpty($meta['hint']);
            $this->assertNotEmpty($meta['label']);
            $this->assertArrayHasKey($key, $target);
            if ($meta['type'] === 'enum') {
                $this->assertSame($target[$key]['values'], $meta['values']);
                $this->assertSame($target[$key]['value_labels'], $meta['value_labels']);
            }
        }
        $this->expectException(InvalidArgumentException::class);
        $schema->schema('color_palette');
    }

    /** CHỨC NĂNG: Đối chiếu hai khuôn DNA. INPUT: Bảng chỉnh tay. OUTPUT: Chỉ DNA riêng có trường kiểu phối. */
    public function test_harmony_stays_in_palette(): void
    {
        $builder = app(VisualColorPaletteDnaBuilder::class);
        $colors = [['role' => 'primary', 'hex' => '#133458'], ['role' => 'secondary', 'hex' => '#86C79A']];
        $original = $builder->build($colors);
        $this->assertArrayNotHasKey('harmony', $original['fields']);
        $this->assertStringNotContainsString('phối kiểu', $original['style_summary']);
        $bridge = app(VisualIngredientDnaBridge::class);
        foreach (VisualColorHarmony::cases() as $type) {
            $dna = $builder->build($colors, harmony: $type->value);
            $this->assertSame($type->value, $dna['fields']['harmony']);
            $this->assertStringContainsString('phối kiểu '.mb_strtolower($type->label()), $dna['style_summary']);
            $this->assertSame($original['fields'], $bridge->toCanonical('color_palette', $dna)['color_mood']);
        }
    }

    /** Kiểm tra toàn luồng. Input: Sáu vai trò màu có tỷ lệ tùy chọn. Output: DNA và mẫu màu hiển thị. */
    public function test_build_bridge_and_present(): void
    {
        $dna = app(VisualColorPaletteDnaBuilder::class)->build([
            ['role' => 'background', 'hex' => '#fff7e6', 'ratio' => 0.62],
            ['role' => 'text', 'hex' => '#532910'],
            ['role' => 'accent', 'hex' => '#fa0'],
            ['role' => 'primary', 'hex' => '#f00', 'ratio' => 0.3],
            ['role' => 'accent', 'hex' => '#ff0'],
            ['role' => 'secondary', 'hex' => '#f60'],
        ], 'festive');
        $fields = $dna['fields'];
        $this->assertSame(['#FF0000', '#FF6600', '#FFAA00', '#FFFF00', '#FFF7E6', '#532910'], $fields['palette_hex']);
        $this->assertSame('warm', $fields['temperature']);
        $this->assertSame('high', $fields['contrast']);
        $this->assertSame('vivid', $fields['saturation']);
        $this->assertSame('festive', $fields['mood_group']);
        $this->assertSame(['role' => 'background', 'hex' => '#FFF7E6', 'ratio' => 0.62,
            'locked' => false, 'allow_override' => true], $fields['color_roles'][0]);
        $this->assertNull($dna['confidence']);
        $this->assertStringNotContainsString('#', $dna['style_summary']);
        $this->assertStringContainsString('cảm xúc lễ hội / tết', $dna['style_summary']);
        $this->assertStringContainsString('chủ đạo đỏ, nền kem, chữ nâu', $dna['style_summary']);
        $this->assertContains('chủ đạo đỏ', $dna['tag_suggestions']);
        $this->assertLessThanOrEqual(5, count($dna['tag_suggestions']));

        $normalized = app(VisualIngredientDnaSchemaService::class)->normalize('color_palette', $dna);
        $this->assertSame($dna, $normalized);
        $canonical = app(VisualIngredientDnaBridge::class)->toCanonical('color_palette', $normalized);
        $this->assertSame($fields, $canonical['color_mood']);
        $this->assertCount(8, $canonical['section_states']);
        foreach ($canonical['section_states'] as $key => $state) {
            $this->assertSame($key === 'color_mood' ? 'applicable' : 'not_applicable', $state);
        }

        $view = app(VisualIngredientDnaPresenter::class)->present('color_palette', [], $dna);
        $items = array_column($view['groups'][0]['items'], null, 'key');
        $this->assertArrayNotHasKey('palette_hex', $items);
        $this->assertSame('Nền #FFF7E6 (62%)', $items['color_roles']['values'][0]);
        $this->assertSame('Chữ #532910', $items['color_roles']['values'][1]);
        $this->assertSame(['role' => 'background', 'label' => 'Nền', 'hex' => '#FFF7E6', 'ratio' => 0.62],
            $items['color_roles']['swatches'][0]);
        $this->assertSame(['key', 'label', 'values'], array_keys($items['temperature']));
    }

    /** Kiểm tra bộ lọc. Input: Mã trùng, vai trò hoặc tỷ lệ sai. Output: Chỉ giữ tối đa tám mục hợp lệ. */
    public function test_normalize_invalid_data(): void
    {
        $schema = app(VisualIngredientDnaSchemaService::class);
        $valid = ['role' => 'accent', 'hex' => 'abc'];
        $invalid = [null, 'bad', ['role' => 'other'] + $valid, ['hex' => 'xyz'] + $valid,
            ['ratio' => 1.1] + $valid, ['ratio' => -0.1] + $valid, ['locked' => 'false'] + $valid,
            ['allow_override' => 1] + $valid];
        $raw = ['color_roles' => $invalid, 'palette_hex' => ['oops', null], 'mood_group' => 'unknown'];
        $this->assertSame([], $schema->normalize('color_palette', ['fields' => $raw])['fields']);
        $raw['palette_hex'] = ['abc', '#AABBCC', 'fff'];
        foreach (range(0, 9) as $n) {
            $raw['color_roles'][] = ['hex' => "#00$n", 'ratio' => $n / 10] + $valid;
            $raw['palette_hex'][] = "#00$n";
        }
        $fields = $schema->normalize('color_palette', ['fields' => $raw])['fields'];
        $this->assertCount(8, $fields['color_roles']);
        $this->assertCount(8, $fields['palette_hex']);
        $this->assertSame('#FFFFFF', $fields['palette_hex'][1]);
        $this->assertSame(0.0, $fields['color_roles'][0]['ratio']);
        $dna = app(VisualColorPaletteDnaBuilder::class)->build([$valid]);
        $this->assertArrayNotHasKey('mood_group', $dna['fields']);
        $this->assertStringNotContainsString('cảm xúc', $dna['style_summary']);
    }
}
