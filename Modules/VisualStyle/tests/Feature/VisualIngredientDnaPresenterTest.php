<?php

namespace Modules\VisualStyle\Tests\Feature;

use Modules\VisualStyle\Services\Dna\VisualIngredientDnaPresenter;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử `VisualIngredientDnaPresenter` cho cả hai nguồn
 * dữ liệu (DNA riêng của ngăn và DNA chung 8 nhóm) không dùng CSDL.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - makePresenter(): khởi tạo presenter dùng `VisualIngredientDnaSchemaService`.
 * - test_presents_ingredient_dna_with_translated_labels_and_catalog_order(): kiểm tra nguồn riêng.
 * - test_formats_boolean_as_co_or_khong(): kiểm tra cả hai giá trị boolean.
 * - test_presents_general_dna_for_typography_with_upgrade_available(): nguồn chung cho ngăn `typography`.
 * - test_presents_general_dna_for_decoration_motif_and_skips_not_applicable(): nguồn chung cho `decoration_motif` và trạng thái `not_applicable`.
 * - test_presents_general_dna_sections_for_other_categories(): ánh xạ nhóm cho `layout_frame`, `background_texture` và ngăn khác.
 * - test_falls_back_to_general_when_ingredient_dna_belongs_to_another_category(): lệch ngăn trong DNA riêng thì dùng nguồn chung.
 * - test_handles_empty_and_malformed_inputs_without_error(): dữ liệu rỗng hoặc sai kiểu không ném lỗi.
 * - test_ignores_nested_arrays_numbers_and_non_string_list_items(): chặn mảng lồng nhau, số và phần tử không phải chuỗi.
 * - sampleField(): lấy một trường thật từ catalog 8 DNA để dựng dữ liệu kiểm thử.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DNA riêng hoặc chung.
 * - OUTPUT: Kiểm tra nhãn hiển thị và gợi ý giải mã lại.
 * =====================================================================
 */
class VisualIngredientDnaPresenterTest extends TestCase
{
    /** CHỨC NĂNG: Tạo instance presenter cho mỗi test case. */
    private function makePresenter(): VisualIngredientDnaPresenter
    {
        return new VisualIngredientDnaPresenter(new VisualIngredientDnaSchemaService());
    }

    /** CHỨC NĂNG: Kiểm tra nguồn riêng đổi nhãn enum, enum_list, string_list, ẩn trường rỗng và giữ đúng thứ tự danh mục. */
    public function test_presents_ingredient_dna_with_translated_labels_and_catalog_order(): void
    {
        $presenter = $this->makePresenter();

        $ingredientDna = [
            'category'          => 'typography',
            'style_summary'     => '  Chữ vẽ cách điệu có quầng sáng  ',
            'style_constraints' => 'Giữ hình dáng chữ, không thêm khung nền',
            'fields'            => [
                'readability'        => 'hard',
                'unknown_field'      => 'phải bị bỏ qua',
                'lettering_mood'     => ['huyền bí', '', '  ', 'huyền bí', 'trang nghiêm'],
                'path_style'         => false,
                'letter_spacing'     => 12,
                'case_style'         => '',
                'stroke_style'       => null,
                'weight'             => 'ultra_custom',
                'size_hierarchy'     => '  Chữ đầu cao gấp đôi các chữ giữa  ',
                'effect_types'       => ['glow', 'outline', 'glow'],
                'attached_ornaments' => [],
                'pictorial_elements' => ['mái cổng cong ở trên cùng', '   '],
                'font_group'         => 'custom_lettering',
            ],
        ];

        $result = $presenter->present('typography', ['style_summary' => 'Tóm tắt cũ'], $ingredientDna);

        $this->assertSame('ingredient', $result['source']);
        $this->assertFalse($result['upgrade_available']);
        $this->assertSame('Chữ vẽ cách điệu có quầng sáng', $result['style_summary']);
        $this->assertSame('Giữ hình dáng chữ, không thêm khung nền', $result['style_constraints']);
        $this->assertCount(1, $result['groups']);

        $group = $result['groups'][0];
        $this->assertSame('typography', $group['key']);
        $this->assertSame('Kiểu chữ', $group['label']);

        $this->assertSame(
            ['font_group', 'pictorial_elements', 'effect_types', 'size_hierarchy', 'weight', 'lettering_mood', 'readability'],
            array_column($group['items'], 'key'),
        );

        $itemsByKey = array_column($group['items'], null, 'key');
        $this->assertSame('Loại chữ', $itemsByKey['font_group']['label']);
        $this->assertSame(['Chữ vẽ / cách điệu riêng'], $itemsByKey['font_group']['values']);
        $this->assertSame(['mái cổng cong ở trên cùng'], $itemsByKey['pictorial_elements']['values']);
        $this->assertSame(['Tỏa sáng quanh chữ', 'Viền ngoài'], $itemsByKey['effect_types']['values']);
        $this->assertSame(['Chữ đầu cao gấp đôi các chữ giữa'], $itemsByKey['size_hierarchy']['values']);
        $this->assertSame(['ultra_custom'], $itemsByKey['weight']['values']);
        $this->assertSame(['huyền bí', 'trang nghiêm'], $itemsByKey['lettering_mood']['values']);
        $this->assertSame(['Khó đọc, chỉ hợp làm logo hoặc tiêu đề'], $itemsByKey['readability']['values']);
    }

    /** CHỨC NĂNG: Kiểm tra nhãn boolean. INPUT: Hai trường đúng và sai. OUTPUT: Hiển thị Có và Không. */
    public function test_formats_boolean_as_co_or_khong(): void
    {
        config()->set('visualstyle.ingredient_dna.test_bool_category', [
            'label'  => 'Ngăn kiểm thử',
            'fields' => [
                'has_border' => ['label' => 'Có viền', 'type' => 'boolean'],
                'is_flat'    => ['label' => 'Phẳng', 'type' => 'boolean'],
            ],
        ]);

        $result = $this->makePresenter()->present('test_bool_category', [], [
            'category' => 'test_bool_category',
            'fields'   => [
                'has_border' => true,
                'is_flat'    => false,
            ],
        ]);

        $this->assertSame('ingredient', $result['source']);
        $this->assertCount(1, $result['groups']);
        $this->assertSame([
            ['key' => 'has_border', 'label' => 'Có viền', 'values' => ['Có']],
            ['key' => 'is_flat', 'label' => 'Phẳng', 'values' => ['Không']],
        ], $result['groups'][0]['items']);
    }

    /** CHỨC NĂNG: Kiểm tra nguồn chung với ngăn `typography` chỉ lấy nhóm typography và bật `upgrade_available`. */
    public function test_presents_general_dna_for_typography_with_upgrade_available(): void
    {
        $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $typoSample = $this->sampleField($catalog, 'typography');
        $decoSample = $this->sampleField($catalog, 'decoration');

        $rawDna = [
            'style_summary'  => 'Chữ đậm hiện đại',
            'section_states' => ['typography' => 'applicable', 'decoration' => 'applicable'],
            'typography'     => [
                $typoSample['key'] => $typoSample['input'],
                'unknown_field'    => 'bị bỏ qua',
            ],
            'decoration'     => [
                $decoSample['key'] => $decoSample['input'],
            ],
        ];

        $result = $this->makePresenter()->present('typography', $rawDna, null);

        $this->assertSame('general', $result['source']);
        $this->assertTrue($result['upgrade_available']);
        $this->assertSame('Chữ đậm hiện đại', $result['style_summary']);
        $this->assertSame('', $result['style_constraints']);
        $this->assertCount(1, $result['groups']);
        $this->assertSame('typography', $result['groups'][0]['key']);
        $this->assertSame($catalog['typography']['label'], $result['groups'][0]['label']);
        $this->assertSame([[
            'key'    => $typoSample['key'],
            'label'  => $typoSample['label'],
            'values' => $typoSample['expected'],
        ]], $result['groups'][0]['items']);
    }

    /** CHỨC NĂNG: Ảnh họa tiết cũ vẫn đọc hai nhóm, có gợi ý nâng cấp và bỏ nhóm không áp dụng. */
    public function test_presents_general_dna_for_decoration_motif_and_skips_not_applicable(): void
    {
        $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $decoSample = $this->sampleField($catalog, 'decoration');
        $illusSample = $this->sampleField($catalog, 'illustration');
        $typoSample = $this->sampleField($catalog, 'typography');

        $rawDna = [
            'style_summary'  => 'Họa tiết hoa văn cổ điển',
            'section_states' => [
                'decoration'   => 'applicable',
                'illustration' => 'applicable',
                'typography'   => 'applicable',
            ],
            'decoration'     => [$decoSample['key'] => $decoSample['input']],
            'illustration'   => [$illusSample['key'] => $illusSample['input']],
            'typography'     => [$typoSample['key'] => $typoSample['input']],
        ];

        $presenter = $this->makePresenter();
        $result = $presenter->present('decoration_motif', $rawDna, null);

        $this->assertSame('general', $result['source']);
        $this->assertTrue($result['upgrade_available']);
        $this->assertSame(['decoration', 'illustration'], array_column($result['groups'], 'key'));

        $rawDna['section_states']['illustration'] = 'not_applicable';
        $filtered = $presenter->present('decoration_motif', $rawDna, null);

        $this->assertSame(['decoration'], array_column($filtered['groups'], 'key'));
    }

    /** CHỨC NĂNG: Kiểm tra ánh xạ nhóm nguồn chung cho `layout_frame`, `background_texture` và ngăn khác. */
    public function test_presents_general_dna_sections_for_other_categories(): void
    {
        $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $rawDna = [];
        foreach (array_keys($catalog) as $section) {
            $sample = $this->sampleField($catalog, $section);
            $rawDna[$section] = [$sample['key'] => $sample['input']];
        }

        $presenter = $this->makePresenter();

        $layout = $presenter->present('layout_frame', $rawDna, null);
        $this->assertSame(['composition', 'environment'], array_column($layout['groups'], 'key'));

        $background = $presenter->present('background_texture', $rawDna, null);
        $this->assertSame(['environment', 'color_mood', 'camera'], array_column($background['groups'], 'key'));

        $other = $presenter->present('other_category', $rawDna, null);
        $this->assertSame(array_keys($catalog), array_column($other['groups'], 'key'));
    }

    /** CHỨC NĂNG: Kiểm tra khi DNA riêng thuộc ngăn khác thì quay về dùng nguồn chung. */
    public function test_falls_back_to_general_when_ingredient_dna_belongs_to_another_category(): void
    {
        $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $typoSample = $this->sampleField($catalog, 'typography');

        $rawDna = [
            'style_summary' => 'Tóm tắt từ DNA chung',
            'typography'    => [$typoSample['key'] => $typoSample['input']],
        ];
        $wrongIngredientDna = [
            'category'          => 'layout_frame',
            'style_summary'     => 'Tóm tắt của ngăn khác',
            'style_constraints' => 'Ràng buộc của ngăn khác',
            'fields'            => ['font_group' => 'handwritten'],
        ];

        $result = $this->makePresenter()->present('typography', $rawDna, $wrongIngredientDna);

        $this->assertSame('general', $result['source']);
        $this->assertTrue($result['upgrade_available']);
        $this->assertSame('Tóm tắt từ DNA chung', $result['style_summary']);
        $this->assertSame('', $result['style_constraints']);
        $this->assertCount(1, $result['groups']);
        $this->assertSame($typoSample['expected'], $result['groups'][0]['items'][0]['values']);
    }

    /** CHỨC NĂNG: Kiểm tra dữ liệu rỗng hoặc sai định dạng không gây lỗi và ẩn hết nhóm rỗng. */
    public function test_handles_empty_and_malformed_inputs_without_error(): void
    {
        $presenter = $this->makePresenter();

        $emptyTypography = $presenter->present('typography', [], null);
        $this->assertSame([
            'source'            => 'general',
            'upgrade_available' => true,
            'style_summary'     => '',
            'style_constraints' => '',
            'groups'            => [],
        ], $emptyTypography);

        $emptyFieldsIngredient = $presenter->present('typography', [], [
            'category' => 'typography',
            'fields'   => [],
        ]);
        $this->assertSame('general', $emptyFieldsIngredient['source']);
        $this->assertTrue($emptyFieldsIngredient['upgrade_available']);
        $this->assertSame([], $emptyFieldsIngredient['groups']);

        $allDroppedIngredient = $presenter->present('typography', [], [
            'category' => 'typography',
            'fields'   => ['font_group' => '   '],
        ]);
        $this->assertSame('ingredient', $allDroppedIngredient['source']);
        $this->assertFalse($allDroppedIngredient['upgrade_available']);
        $this->assertSame([], $allDroppedIngredient['groups']);

        $malformedGeneral = $presenter->present('', [
            'typography'     => 'không phải mảng',
            'section_states' => 'không phải mảng',
            'style_summary'  => ['không phải chuỗi'],
        ], null);
        $this->assertSame('general', $malformedGeneral['source']);
        $this->assertFalse($malformedGeneral['upgrade_available']);
        $this->assertSame('', $malformedGeneral['style_summary']);
        $this->assertSame([], $malformedGeneral['groups']);
    }

    /** CHỨC NĂNG: Kiểm tra mảng lồng nhau (như `color_roles`), số và phần tử không phải chuỗi không lọt ra kết quả. */
    public function test_ignores_nested_arrays_numbers_and_non_string_list_items(): void
    {
        $presenter = $this->makePresenter();

        $ingredientResult = $presenter->present('typography', [], [
            'category' => 'typography',
            'fields'   => [
                'font_group'         => ['primary' => 'custom_lettering'],
                'pictorial_elements' => [['name' => 'mái cổng']],
                'effect_types'       => [['nested' => 'glow'], 123, 4.5, true, false, null, '', '   ', 'glow'],
                'weight'             => 700,
            ],
        ]);

        $this->assertCount(1, $ingredientResult['groups']);
        $this->assertSame([[
            'key'    => 'effect_types',
            'label'  => 'Hiệu ứng chữ',
            'values' => ['Tỏa sáng quanh chữ'],
        ]], $ingredientResult['groups'][0]['items']);

        $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $colorMoodFields = array_keys($catalog['color_mood']['fields'] ?? []);
        $this->assertNotEmpty($colorMoodFields);

        $nestedKey = in_array('color_roles', $colorMoodFields, true) ? 'color_roles' : $colorMoodFields[0];
        $secondKey = $nestedKey === $colorMoodFields[0]
            ? ($colorMoodFields[1] ?? $nestedKey)
            : $colorMoodFields[0];

        $generalResult = $presenter->present('background_texture', [
            'color_mood' => [
                $nestedKey => ['primary' => '#FFFFFF', 'accent' => '#000000'],
                $secondKey => [['role' => 'primary', 'hex' => '#FFFFFF']],
            ],
        ], null);

        $this->assertSame('general', $generalResult['source']);
        $this->assertSame([], $generalResult['groups']);
    }

    /**
     * CHỨC NĂNG: Chọn một trường có sẵn trong catalog 8 DNA để dựng dữ liệu kiểm thử.
     *
     * @param  array<string, array{label: string, fields: array<string, mixed>}>  $catalog
     * @return array{key: string, label: string, input: string, expected: list<string>}
     */
    private function sampleField(array $catalog, string $section): array
    {
        $fields = $catalog[$section]['fields'] ?? [];
        $this->assertNotEmpty($fields, "Nhóm {$section} phải có trường trong fieldCatalogV2.");

        foreach ($fields as $fieldKey => $meta) {
            if (! is_array($meta)) {
                continue;
            }
            $valueLabels = is_array($meta['value_labels'] ?? null) ? $meta['value_labels'] : [];
            foreach ($valueLabels as $code => $vietnameseLabel) {
                if (is_string($code) && trim($code) !== '' && is_string($vietnameseLabel) && trim($vietnameseLabel) !== '') {
                    $label = is_string($meta['label'] ?? null) && trim($meta['label']) !== ''
                        ? trim($meta['label'])
                        : (string) $fieldKey;

                    return [
                        'key'      => (string) $fieldKey,
                        'label'    => $label,
                        'input'    => $code,
                        'expected' => [trim($vietnameseLabel)],
                    ];
                }
            }
        }

        $firstKey = (string) array_key_first($fields);
        $firstMeta = is_array($fields[$firstKey] ?? null) ? $fields[$firstKey] : [];
        $label = is_string($firstMeta['label'] ?? null) && trim($firstMeta['label']) !== ''
            ? trim($firstMeta['label'])
            : $firstKey;

        return [
            'key'      => $firstKey,
            'label'    => $label,
            'input'    => 'Giá trị mẫu',
            'expected' => ['Giá trị mẫu'],
        ];
    }
}
