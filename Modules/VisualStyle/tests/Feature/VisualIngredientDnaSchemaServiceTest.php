<?php

namespace Modules\VisualStyle\Tests\Feature;

use InvalidArgumentException;
use Modules\VisualStyle\Services\Dna\VisualIngredientDnaSchemaService;
use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ kiểm thử cho `VisualIngredientDnaSchemaService` và
 * tính nhất quán của toàn bộ danh mục `config('visualstyle.ingredient_dna')`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - test_supports_and_unsupported_category_behavior():
 *   Kiểm tra `supports()`, `catalog()`, `fields()` và ngoại lệ của `schema()`.
 * - test_typography_schema_is_strict_recursively_and_excludes_unrelated_fields():
 *   Kiểm tra schema `typography` strict đệ quy và không chứa khóa ngoài phạm vi.
 * - test_all_ingredient_dna_catalog_fields_have_valid_metadata_and_maps_to():
 *   Kiểm tra mọi danh mục có đủ `maps_to`, `type`, `value_labels` và đích 8 DNA.
 * - test_enum_fields_with_maps_to_match_target_dna_values():
 *   Kiểm tra mọi giá trị của trường `enum` nằm trong `values` trường 8 DNA đích.
 * - test_normalize_handles_messy_and_invalid_ai_payloads():
 *   Kiểm tra `normalize()` lọc dữ liệu sai, giữ đúng thứ tự và không ném lỗi.
 * - test_normalize_preserves_vietnamese_diacritics_in_sample_text_and_respects_limits():
 *   Kiểm tra `normalize()` giữ nguyên dấu tiếng Việt ở `sample_text` và giới hạn số mục.
 * - assertStrictObjectsRecursive(): trợ giúp kiểm tra `required` và `additionalProperties` đệ quy.
 * - collectObjectPropertyKeys(): trợ giúp gom toàn bộ khóa thuộc tính trong schema.
 * =====================================================================
 */
class VisualIngredientDnaSchemaServiceTest extends TestCase
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `supports()` đúng với `typography`, sai với ngăn
     *            chưa có danh mục hoặc null, và `schema()` ném ngoại lệ tiếng Việt.
     * =====================================================================
     * INPUT : Các mã ngăn `typography`, `full_design`, `khong_co`, `null`.
     * OUTPUT: void; assertions cho `supports()`, `catalog()`, `fields()` và ngoại lệ.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_supports_and_unsupported_category_behavior(): void
    {
        $service = new VisualIngredientDnaSchemaService();

        $this->assertTrue($service->supports('typography'));
        $this->assertFalse($service->supports('full_design'));
        $this->assertFalse($service->supports('khong_co'));
        $this->assertFalse($service->supports(null));

        $this->assertNotSame([], $service->catalog('typography'));
        $this->assertNotSame([], $service->fields('typography'));
        $this->assertSame([], $service->catalog('full_design'));
        $this->assertSame([], $service->fields('khong_co'));

        try {
            $service->schema('full_design');
            $this->fail('Kỳ vọng ném InvalidArgumentException với ngăn chưa có danh mục.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('full_design', $e->getMessage());
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra schema `typography` có `required` khớp đúng mọi khóa
     *            ở mọi cấp object và không chứa `lens_type`, `technique`, `palette_hex`.
     * =====================================================================
     * INPUT : Schema sinh bởi `VisualIngredientDnaSchemaService::schema('typography')`.
     * OUTPUT: void; assertions đệ quy cho strict schema và danh sách khóa.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_typography_schema_is_strict_recursively_and_excludes_unrelated_fields(): void
    {
        $service = new VisualIngredientDnaSchemaService();
        $schema = $service->schema('typography');

        $this->assertStrictObjectsRecursive($schema);

        $allKeys = $this->collectObjectPropertyKeys($schema);
        foreach (['lens_type', 'technique', 'palette_hex'] as $forbiddenKey) {
            $this->assertNotContains($forbiddenKey, $allKeys, "Schema typography không được chứa khóa '{$forbiddenKey}'.");
        }

        $rootProps = $schema['properties'];
        $this->assertSame(
            ['fields', 'style_summary', 'style_constraints', 'tag_suggestions', 'confidence', 'content_exclusions'],
            array_keys($rootProps),
        );
        $this->assertSame('string', $rootProps['style_summary']['type']);
        $this->assertSame('string', $rootProps['style_constraints']['type']);
        $this->assertSame('number', $rootProps['confidence']['type']);
        $this->assertSame(
            'Tối đa 5 thẻ tiếng Việt tự đặt theo những gì nhìn thấy; không đoán ngành hàng.',
            $rootProps['tag_suggestions']['description'],
        );

        $exclusions = $rootProps['content_exclusions']['properties'];
        $this->assertSame(
            ['brand_names', 'product_names', 'contact_info', 'characters_or_mascots', 'sample_text'],
            array_keys($exclusions),
        );

        $fieldProps = $rootProps['fields']['properties'];
        $this->assertSame(['string', 'null'], $fieldProps['font_group']['type']);
        $this->assertNull(end($fieldProps['font_group']['enum']));
        $this->assertSame(['array', 'null'], $fieldProps['effect_types']['type']);
        $this->assertArrayHasKey('enum', $fieldProps['effect_types']['items']);
        $this->assertSame(['array', 'null'], $fieldProps['pictorial_elements']['type']);
        $this->assertSame(['type' => 'string'], $fieldProps['pictorial_elements']['items']);
        $this->assertSame(['string', 'null'], $fieldProps['size_hierarchy']['type']);
        $this->assertArrayNotHasKey('enum', $fieldProps['size_hierarchy']);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra toàn bộ trường của mọi danh mục trong
     *            `config('visualstyle.ingredient_dna')` có `maps_to`, `type` hợp lệ,
     *            `value_labels` khớp `values` và đích `maps_to` tồn tại trong 8 DNA.
     * =====================================================================
     * INPUT : Toàn bộ config `visualstyle.ingredient_dna` và `fieldCatalogV2()`.
     * OUTPUT: void; assertions toàn vẹn cấu hình danh mục.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_all_ingredient_dna_catalog_fields_have_valid_metadata_and_maps_to(): void
    {
        $catalogs = (array) config('visualstyle.ingredient_dna', []);
        $this->assertNotEmpty($catalogs, 'Phải có ít nhất một danh mục trong visualstyle.ingredient_dna.');

        $allowedTypes = ['enum', 'enum_list', 'string_list', 'text', 'boolean'];
        // Hai kiểu màu chỉ dành cho ngăn đo trực tiếp, vì schema gửi AI không dựng được chúng.
        $measuredTypes = [...$allowedTypes, 'color_roles', 'hex_list'];
        $dnaCatalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();

        foreach ($catalogs as $category => $catalog) {
            $this->assertIsArray($catalog, "Danh mục '{$category}' phải là mảng.");
            $fields = (array) ($catalog['fields'] ?? []);
            $this->assertNotEmpty($fields, "Danh mục '{$category}' phải có ít nhất một trường.");

            foreach ($fields as $fieldName => $meta) {
                $path = "{$category}.{$fieldName}";
                $this->assertIsArray($meta, "{$path}: định nghĩa trường phải là mảng.");
                $this->assertArrayHasKey('maps_to', $meta, "{$path}: bắt buộc khai báo khóa maps_to.");

                $type = $meta['type'] ?? null;
                $types = ($catalog['analysis_mode'] ?? null) === 'measured' ? $measuredTypes : $allowedTypes;
                $this->assertContains($type, $types, "{$path}: type không hợp lệ với ngăn này.");

                if (in_array($type, ['enum', 'enum_list'], true)) {
                    $values = $meta['values'] ?? null;
                    $valueLabels = $meta['value_labels'] ?? null;
                    $this->assertIsArray($values, "{$path}: thiếu mảng values.");
                    $this->assertNotEmpty($values, "{$path}: values không được rỗng.");
                    $this->assertIsArray($valueLabels, "{$path}: thiếu mảng value_labels.");
                    $this->assertSame(array_values($values), array_keys($valueLabels), "{$path}: value_labels phải khớp đúng values.");
                }

                $mapsTo = $meta['maps_to'];
                if ($mapsTo !== null) {
                    $this->assertIsString($mapsTo, "{$path}: maps_to phải là chuỗi hoặc null.");
                    $parts = explode('.', $mapsTo, 2);
                    $this->assertCount(2, $parts, "{$path}: maps_to '{$mapsTo}' phải có dạng 'nhóm.trường'.");
                    [$section, $targetField] = $parts;
                    $this->assertArrayHasKey($section, $dnaCatalog, "{$path}: nhóm '{$section}' không tồn tại trong 8 DNA.");
                    $this->assertArrayHasKey(
                        $targetField,
                        (array) ($dnaCatalog[$section]['fields'] ?? []),
                        "{$path}: trường '{$mapsTo}' không tồn tại trong fieldCatalogV2().",
                    );
                }
            }
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra với mọi trường `enum` có `maps_to` trỏ tới trường
     *            8 DNA có danh sách `values`, toàn bộ giá trị đều nằm trong đích.
     * =====================================================================
     * INPUT : Toàn bộ config `visualstyle.ingredient_dna` và `fieldCatalogV2()`.
     * OUTPUT: void; assertions cho từng giá trị enum.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_enum_fields_with_maps_to_match_target_dna_values(): void
    {
        $catalogs = (array) config('visualstyle.ingredient_dna', []);
        $dnaCatalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $checkedCount = 0;

        foreach ($catalogs as $category => $catalog) {
            foreach ((array) ($catalog['fields'] ?? []) as $fieldName => $meta) {
                if (($meta['type'] ?? null) !== 'enum') {
                    continue;
                }
                $mapsTo = $meta['maps_to'] ?? null;
                if (! is_string($mapsTo) || ! str_contains($mapsTo, '.')) {
                    continue;
                }

                [$section, $targetField] = explode('.', $mapsTo, 2);
                $targetValues = (array) ($dnaCatalog[$section]['fields'][$targetField]['values'] ?? []);
                if ($targetValues === []) {
                    continue;
                }

                $checkedCount++;
                foreach ((array) ($meta['values'] ?? []) as $value) {
                    $this->assertContains(
                        $value,
                        $targetValues,
                        "Giá trị '{$value}' của {$category}.{$fieldName} không có trong values của {$mapsTo}.",
                    );
                }
            }
        }

        $this->assertGreaterThan(0, $checkedCount, 'Phải kiểm tra ít nhất một trường enum có maps_to tới trường 8 DNA có values.');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `normalize()` với dữ liệu AI lẫn lộn (enum sai,
     *            danh sách lỗi/trùng/quá dài, trường lạ, `fields` là chuỗi,
     *            `confidence` vượt ngưỡng, thiếu `content_exclusions`, kiểu bool).
     * =====================================================================
     * INPUT : Các payload thô lẫn lộn và sai kiểu.
     * OUTPUT: void; assertions dữ liệu đầu ra sạch, đúng khóa và không ném lỗi.
     * SIDE EFFECT: Tạm cấu hình một ngăn thử nghiệm trong bộ nhớ để kiểm tra `boolean`.
     * =====================================================================
     */
    public function test_normalize_handles_messy_and_invalid_ai_payloads(): void
    {
        $service = new VisualIngredientDnaSchemaService();

        $messy = [
            'fields' => [
                'weight'             => 'bold',
                'font_group'         => 'khong_hop_le',
                'pictorial_elements' => [123, '', '   ', '  mái cổng cong  ', 'mái cổng cong', 'vật 2', 'vật 3', 'vật 4', 'vật 5', 'vật 6'],
                'attached_ornaments' => ['   ', 456],
                'effect_types'       => ['glow', 'hieu_ung_la', 'glow', 99, 'outline', 'emboss', 'neon', 'metallic'],
                'line_arrangement'   => null,
                'size_hierarchy'     => '  ' . str_repeat('a', 350),
                'unknown_extra'      => 'phai_bi_bo',
            ],
            'style_summary'     => '  ' . str_repeat('s', 550),
            'style_constraints' => ['khong_phai_chuoi'],
            'tag_suggestions'   => ['thẻ 1', '', 'thẻ 1', 123, 'thẻ 2', 'thẻ 3', 'thẻ 4', 'thẻ 5', 'thẻ 6'],
            'confidence'        => 7,
        ];

        $result = $service->normalize('typography', $messy);

        $this->assertSame([
            'schema_version',
            'category',
            'fields',
            'style_summary',
            'style_constraints',
            'tag_suggestions',
            'confidence',
            'content_exclusions',
        ], array_keys($result));

        $this->assertSame('1.0', $result['schema_version']);
        $this->assertSame('typography', $result['category']);
        $this->assertSame(
            ['pictorial_elements', 'effect_types', 'size_hierarchy', 'weight'],
            array_keys($result['fields']),
        );
        $this->assertSame(['mái cổng cong', 'vật 2', 'vật 3', 'vật 4', 'vật 5'], $result['fields']['pictorial_elements']);
        $this->assertSame(['glow', 'outline', 'emboss', 'neon'], $result['fields']['effect_types']);
        $this->assertSame(300, mb_strlen($result['fields']['size_hierarchy'], 'UTF-8'));
        $this->assertSame('bold', $result['fields']['weight']);

        $this->assertSame(500, mb_strlen($result['style_summary'], 'UTF-8'));
        $this->assertSame('', $result['style_constraints']);
        $this->assertSame(['thẻ 1', 'thẻ 2', 'thẻ 3', 'thẻ 4', 'thẻ 5'], $result['tag_suggestions']);
        $this->assertSame(1.0, $result['confidence']);
        $this->assertSame([
            'brand_names'           => [],
            'product_names'         => [],
            'contact_info'          => [],
            'characters_or_mascots' => [],
            'sample_text'           => [],
        ], $result['content_exclusions']);

        // `fields` là chuỗi và `confidence` không phải số -> không ném lỗi.
        $stringFields = $service->normalize('typography', [
            'fields'     => 'khong_phai_mang',
            'confidence' => 'rat_cao',
        ]);
        $this->assertSame([], $stringFields['fields']);
        $this->assertNull($stringFields['confidence']);

        // Ngăn chưa có danh mục -> `fields` rỗng, không ném lỗi.
        $unsupported = $service->normalize('khong_co', [
            'fields'     => ['font_group' => 'calligraphy'],
            'confidence' => 0.4567,
        ]);
        $this->assertSame([], $unsupported['fields']);
        $this->assertSame('khong_co', $unsupported['category']);
        $this->assertSame(0.457, $unsupported['confidence']);

        // Kiểm tra kiểu `boolean` chỉ nhận đúng bool (giữ false, bỏ 'true'/1).
        $originalCatalogs = config('visualstyle.ingredient_dna', []);
        config()->set('visualstyle.ingredient_dna._test_bool_category', [
            'schema_version' => '1.0',
            'fields'         => [
                'flag_true'   => ['type' => 'boolean', 'hint' => 'Cờ bật', 'maps_to' => null],
                'flag_false'  => ['type' => 'boolean', 'hint' => 'Cờ tắt', 'maps_to' => null],
                'flag_string' => ['type' => 'boolean', 'hint' => 'Sai kiểu chuỗi', 'maps_to' => null],
                'flag_int'    => ['type' => 'boolean', 'hint' => 'Sai kiểu số', 'maps_to' => null],
            ],
        ]);

        try {
            $boolResult = $service->normalize('_test_bool_category', [
                'fields' => [
                    'flag_true'   => true,
                    'flag_false'  => false,
                    'flag_string' => 'true',
                    'flag_int'    => 1,
                ],
            ]);
            $this->assertSame(['flag_true' => true, 'flag_false' => false], $boolResult['fields']);
        } finally {
            config()->set('visualstyle.ingredient_dna', $originalCatalogs);
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra `normalize()` giữ nguyên dấu tiếng Việt ở `sample_text`
     *            và áp đúng giới hạn 20 cho `sample_text`, 10 cho các khóa còn lại.
     * =====================================================================
     * INPUT : Payload có `content_exclusions.sample_text` mang dấu tiếng Việt và danh sách dài.
     * OUTPUT: void; assertions bảo toàn chuỗi tiếng Việt và giới hạn phần tử.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    public function test_normalize_preserves_vietnamese_diacritics_in_sample_text_and_respects_limits(): void
    {
        $service = new VisualIngredientDnaSchemaService();

        $sampleTexts = ['  Phở Bò Hà Nội  ', 'ĐẶC SẢN MIỀN TÂY', 'Mừng Xuân Ất Tỵ', 'Phở Bò Hà Nội'];
        for ($i = 1; $i <= 22; $i++) {
            $sampleTexts[] = "Cụm chữ tiếng Việt số {$i}";
        }

        $brands = [];
        for ($i = 1; $i <= 15; $i++) {
            $brands[] = "Thương hiệu {$i}";
        }

        $result = $service->normalize('typography', [
            'content_exclusions' => [
                'brand_names' => $brands,
                'sample_text' => $sampleTexts,
            ],
        ]);

        $exclusions = $result['content_exclusions'];
        $this->assertCount(10, $exclusions['brand_names']);
        $this->assertCount(20, $exclusions['sample_text']);
        $this->assertSame('Phở Bò Hà Nội', $exclusions['sample_text'][0]);
        $this->assertSame('ĐẶC SẢN MIỀN TÂY', $exclusions['sample_text'][1]);
        $this->assertSame('Mừng Xuân Ất Tỵ', $exclusions['sample_text'][2]);
        $this->assertSame('Cụm chữ tiếng Việt số 1', $exclusions['sample_text'][3]);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra đệ quy mọi node kiểu `object` trong JSON Schema đều
     *            có `required` khớp đúng `properties` và `additionalProperties=false`.
     * =====================================================================
     * INPUT : array<string, mixed> $node — node schema; string $path — đường dẫn debug.
     * OUTPUT: void.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    private function assertStrictObjectsRecursive(array $node, string $path = '$'): void
    {
        if (($node['type'] ?? null) === 'object') {
            $this->assertArrayHasKey('properties', $node, "{$path}: thiếu properties.");
            $this->assertIsArray($node['properties'], "{$path}: properties phải là mảng.");
            $this->assertArrayHasKey('required', $node, "{$path}: thiếu required.");
            $this->assertSame(array_keys($node['properties']), $node['required'], "{$path}: required phải khớp đúng mọi khóa.");
            $this->assertArrayHasKey('additionalProperties', $node, "{$path}: thiếu additionalProperties.");
            $this->assertFalse($node['additionalProperties'], "{$path}: additionalProperties phải là false.");

            foreach ($node['properties'] as $key => $child) {
                if (is_array($child)) {
                    $this->assertStrictObjectsRecursive($child, "{$path}.{$key}");
                }
            }
        }

        if (isset($node['items']) && is_array($node['items'])) {
            $this->assertStrictObjectsRecursive($node['items'], "{$path}[]");
        }
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thu thập toàn bộ tên khóa thuộc tính ở mọi cấp object trong schema.
     * =====================================================================
     * INPUT : array<string, mixed> $node — node schema gốc hoặc con.
     * OUTPUT: list<string> — danh sách tên khóa thuộc tính.
     * SIDE EFFECT: Không.
     * =====================================================================
     */
    private function collectObjectPropertyKeys(array $node): array
    {
        $keys = [];
        if (($node['type'] ?? null) === 'object' && is_array($node['properties'] ?? null)) {
            foreach ($node['properties'] as $key => $child) {
                $keys[] = (string) $key;
                if (is_array($child)) {
                    $keys = array_merge($keys, $this->collectObjectPropertyKeys($child));
                }
            }
        }

        if (isset($node['items']) && is_array($node['items'])) {
            $keys = array_merge($keys, $this->collectObjectPropertyKeys($node['items']));
        }

        return $keys;
    }
}
