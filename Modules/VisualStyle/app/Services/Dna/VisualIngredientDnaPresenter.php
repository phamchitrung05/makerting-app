<?php

namespace Modules\VisualStyle\Services\Dna;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuyển dữ liệu DNA của một chất liệu (nguồn DNA riêng
 * theo ngăn hoặc DNA chung 8 nhóm) thành danh sách nhóm, nhãn và giá trị
 * tiếng Việt sẵn sàng hiển thị trên giao diện.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận service đọc danh mục DNA riêng theo ngăn.
 * - present(): dựng dữ liệu hiển thị DNA cho một chất liệu.
 * - hasMatchingIngredientDna(): kiểm tra điều kiện dùng DNA riêng của ngăn.
 * - presentIngredient(): dựng nhóm hiển thị từ DNA riêng của ngăn.
 * - presentGeneral(): dựng các nhóm hiển thị từ DNA chung 8 nhóm.
 * - resolveGeneralSections(): chọn danh sách nhóm 8 DNA cần hiển thị theo ngăn.
 * - buildItems(): duyệt trường theo thứ tự danh mục, bỏ trường lạ và trường rỗng.
 * - swatches(): chuẩn hóa màu kèm nhãn vai trò và tỷ lệ.
 * - formatValue(): chuẩn hóa và đổi nhãn giá trị trường sang danh sách chuỗi.
 * - mapValueLabel(): đổi mã sang nhãn tiếng Việt từ `value_labels` nếu có.
 * - cleanString(): cắt khoảng trắng cho chuỗi, trả rỗng nếu không phải chuỗi.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Ngăn chất liệu và dữ liệu DNA.
 * - OUTPUT: Nhóm hiển thị kèm mẫu màu nếu có vai trò.
 *
 * @phpstan-type Swatch array{role: string, label: string, hex: string, ratio: float|null}
 * @phpstan-type DnaItem array{key: string, label: string, values: list<string>, swatches?: list<Swatch>}
 * =====================================================================
 */
class VisualIngredientDnaPresenter
{
    /**
     * Ánh xạ ngăn chất liệu sang các nhóm thuộc 8 DNA khi dùng nguồn chung.
     *
     * @var array<string, list<string>>
     */
    private const GENERAL_SECTIONS_BY_CATEGORY = [
        'typography'         => ['typography'],
        'layout_frame'       => ['composition', 'environment'],
        'background_texture' => ['environment', 'color_mood', 'camera'],
        'color_palette'      => ['color_mood'],
        'decoration_motif'   => ['decoration', 'illustration'],
    ];

    /**
     * CHỨC NĂNG: Khởi tạo presenter với service danh mục DNA riêng theo ngăn.
     */
    public function __construct(
        private readonly VisualIngredientDnaSchemaService $schema,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Đổi kết quả giải mã DNA của chất liệu sang cấu trúc hiển thị tiếng Việt.
     * =====================================================================
     * INPUT : string $category — mã ngăn chất liệu;
     *         array<string, mixed> $rawDna — dữ liệu 8 nhóm DNA chung;
     *         array<string, mixed>|null $ingredientDna — dữ liệu DNA riêng theo ngăn (nếu có).
     * OUTPUT: array{source: 'ingredient'|'general', upgrade_available: bool, style_summary: string,
     *               style_constraints: string, groups: list<array{key: string, label: string,
     *               items: list<DnaItem>}>}
     * SIDE EFFECT: Không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $rawDna
     * @param  array<string, mixed>|null  $ingredientDna
     * @return array{
     *     source: 'ingredient'|'general',
     *     upgrade_available: bool,
     *     style_summary: string,
     *     style_constraints: string,
     *     groups: list<array{key: string, label: string, items: list<DnaItem>}>
     * }
     */
    public function present(string $category, array $rawDna, ?array $ingredientDna): array
    {
        if ($ingredientDna !== null && $this->hasMatchingIngredientDna($category, $ingredientDna)) {
            return $this->presentIngredient($category, $ingredientDna);
        }

        return $this->presentGeneral($category, $rawDna);
    }

    /**
     * CHỨC NĂNG: Kiểm tra `$ingredientDna` có khớp ngăn, có danh mục riêng và `fields` khác rỗng không.
     *
     * @param  array<string, mixed>  $ingredientDna
     */
    private function hasMatchingIngredientDna(string $category, array $ingredientDna): bool
    {
        if (! $this->schema->supports($category)) {
            return false;
        }

        $fields = $ingredientDna['fields'] ?? null;

        return ($ingredientDna['category'] ?? null) === $category
            && is_array($fields)
            && $fields !== [];
    }

    /**
     * CHỨC NĂNG: Dựng dữ liệu hiển thị một nhóm duy nhất từ DNA riêng của ngăn.
     *
     * @param  array<string, mixed>  $ingredientDna
     * @return array{
     *     source: 'ingredient',
     *     upgrade_available: bool,
     *     style_summary: string,
     *     style_constraints: string,
     *     groups: list<array{key: string, label: string, items: list<DnaItem>}>
     * }
     */
    private function presentIngredient(string $category, array $ingredientDna): array
    {
        $catalog = $this->schema->catalog($category);
        $rawFields = is_array($ingredientDna['fields'] ?? null) ? $ingredientDna['fields'] : [];
        $items = $this->buildItems($this->schema->fields($category), $rawFields);
        $label = $this->cleanString($catalog['label'] ?? null);

        return [
            'source'            => 'ingredient',
            'upgrade_available' => false,
            'style_summary'     => $this->cleanString($ingredientDna['style_summary'] ?? null),
            'style_constraints' => $this->cleanString($ingredientDna['style_constraints'] ?? null),
            'groups'            => $items === [] ? [] : [[
                'key'   => $category,
                'label' => $label !== '' ? $label : $category,
                'items' => $items,
            ]],
        ];
    }

    /**
     * CHỨC NĂNG: Dựng các nhóm hiển thị từ DNA chung 8 nhóm theo ngăn chất liệu.
     *
     * @param  array<string, mixed>  $rawDna
     * @return array{
     *     source: 'general',
     *     upgrade_available: bool,
     *     style_summary: string,
     *     style_constraints: string,
     *     groups: list<array{key: string, label: string, items: list<DnaItem>}>
     * }
     */
    private function presentGeneral(string $category, array $rawDna): array
    {
        $catalog = VisualStyleDnaV2SchemaService::fieldCatalogV2();
        $sectionStates = is_array($rawDna['section_states'] ?? null) ? $rawDna['section_states'] : [];
        $groups = [];

        foreach ($this->resolveGeneralSections($category, $catalog) as $sectionKey) {
            if (! isset($catalog[$sectionKey]) || ! is_array($catalog[$sectionKey])) {
                continue;
            }
            if (($sectionStates[$sectionKey] ?? null) === 'not_applicable') {
                continue;
            }

            $sectionData = $rawDna[$sectionKey] ?? null;
            if (! is_array($sectionData) || $sectionData === []) {
                continue;
            }

            $fieldCatalog = is_array($catalog[$sectionKey]['fields'] ?? null) ? $catalog[$sectionKey]['fields'] : [];
            $items = $this->buildItems($fieldCatalog, $sectionData);
            if ($items === []) {
                continue;
            }

            $label = $this->cleanString($catalog[$sectionKey]['label'] ?? null);
            $groups[] = [
                'key'   => $sectionKey,
                'label' => $label !== '' ? $label : $sectionKey,
                'items' => $items,
            ];
        }

        return [
            'source'            => 'general',
            'upgrade_available' => $this->schema->supports($category),
            'style_summary'     => $this->cleanString($rawDna['style_summary'] ?? null),
            'style_constraints' => $this->cleanString($rawDna['style_constraints'] ?? null),
            'groups'            => $groups,
        ];
    }

    /**
     * CHỨC NĂNG: Trả danh sách khóa nhóm 8 DNA cần hiển thị cho ngăn chất liệu.
     *
     * @param  array<string, mixed>  $catalog
     * @return list<string>
     */
    private function resolveGeneralSections(string $category, array $catalog): array
    {
        return self::GENERAL_SECTIONS_BY_CATEGORY[$category] ?? array_values(array_map('strval', array_keys($catalog)));
    }

    /**
     * CHỨC NĂNG: Duyệt trường theo danh mục, hiển thị cả Có và Không cho trường boolean.
     * INPUT : Danh mục và dữ liệu. OUTPUT: Các mục có giá trị theo thứ tự khai báo.
     *
     * @param  array<string, mixed>  $fieldCatalog
     * @param  array<string, mixed>  $data
     * @return list<DnaItem>
     */
    private function buildItems(array $fieldCatalog, array $data): array
    {
        $items = [];
        $swatches = ($fieldCatalog['color_roles']['type'] ?? null) === 'color_roles'
            ? $this->swatches($data['color_roles'] ?? null)
            : [];

        foreach ($fieldCatalog as $fieldKey => $meta) {
            $key = (string) $fieldKey;
            if (! is_array($meta) || ! array_key_exists($key, $data)) {
                continue;
            }

            $type = $meta['type'] ?? null;
            if ($type === 'hex_list' && $swatches !== []) {
                continue;
            }
            if ($type === 'color_roles') {
                if ($swatches !== []) {
                    $items[] = [
                        'key' => $key,
                        'label' => $meta['label'] ?? $key,
                        'values' => array_map(static fn (array $s): string => $s['label'].' '.$s['hex']
                            .($s['ratio'] === null ? '' : ' ('.round($s['ratio'] * 100).'%)'), $swatches),
                        'swatches' => $swatches,
                    ];
                }
                continue;
            }

            $valueLabels = is_array($meta['value_labels'] ?? null) ? $meta['value_labels'] : [];
            $values = $type === 'boolean' && is_bool($data[$key])
                ? [$data[$key] ? 'Có' : 'Không']
                : $this->formatValue($data[$key], $valueLabels);
            if ($values === []) {
                continue;
            }

            $label = $this->cleanString($meta['label'] ?? null);
            $items[] = [
                'key'    => $key,
                'label'  => $label !== '' ? $label : $key,
                'values' => $values,
            ];
        }

        return $items;
    }

    /**
     * CHỨC NĂNG: Đổi vai trò thành mẫu màu. INPUT: Giá trị thô. OUTPUT: Mẫu màu hợp lệ theo thứ tự nhập.
     * @return list<Swatch>
     */
    private function swatches(mixed $value): array
    {
        $labels = $this->schema->fields('color_palette')['color_roles']['role_labels'] ?? [];
        $dna = $this->schema->normalize('color_palette', ['fields' => ['color_roles' => $value]]);

        return array_map(static fn (array $row): array => [
            'role' => $row['role'],
            'label' => $labels[$row['role']],
            'hex' => $row['hex'],
            'ratio' => $row['ratio'],
        ], $dna['fields']['color_roles'] ?? []);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa giá trị một trường thành danh sách chuỗi tiếng Việt; bỏ false, số, mảng lồng nhau, null, rỗng.
     *
     * @param  array<string, mixed>  $valueLabels
     * @return list<string>
     */
    private function formatValue(mixed $value, array $valueLabels): array
    {
        if (is_bool($value)) {
            return $value ? ['Có'] : [];
        }

        if (is_string($value)) {
            $trimmed = trim($value);

            return $trimmed === '' ? [] : [$this->mapValueLabel($trimmed, $valueLabels)];
        }

        if (is_array($value) && $value !== [] && array_is_list($value)) {
            $out = [];
            foreach ($value as $entry) {
                if (! is_string($entry)) {
                    continue;
                }
                $trimmed = trim($entry);
                if ($trimmed === '') {
                    continue;
                }
                $mapped = $this->mapValueLabel($trimmed, $valueLabels);
                if (! in_array($mapped, $out, true)) {
                    $out[] = $mapped;
                }
            }

            return $out;
        }

        return [];
    }

    /**
     * CHỨC NĂNG: Đổi mã sang nhãn trong `value_labels`; nếu không có thì giữ nguyên chuỗi.
     *
     * @param  array<string, mixed>  $valueLabels
     */
    private function mapValueLabel(string $code, array $valueLabels): string
    {
        $label = $this->cleanString($valueLabels[$code] ?? null);

        return $label !== '' ? $label : $code;
    }

    /**
     * CHỨC NĂNG: Cắt khoảng trắng hai đầu cho chuỗi, trả rỗng nếu không phải chuỗi.
     */
    private function cleanString(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
