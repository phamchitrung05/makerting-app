<?php

namespace Modules\VisualStyle\Services\Dna;

use Modules\VisualStyle\Enums\VisualIngredientCategory;
use Modules\VisualStyle\Enums\VisualReferenceRole;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cầu nối thuần (không DB, không HTTP) đổi DNA riêng của
 * ngăn chất liệu sang khuôn 8 nhóm DNA chuẩn và quy định quyền đóng góp
 * từng trường khi ghép chất liệu vào thiết kế.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): nhận dịch vụ đọc danh mục.
 * - toCanonical(): đổi DNA ngăn chất liệu sang khuôn 8 nhóm chuẩn v2.
 * - applyTraits(): chồng đặc trưng chất liệu lên nhóm DNA hiện có theo quyền.
 * - companionFields(): trả trường ở nhóm khác kéo theo khi chọn ngăn cho nhóm.
 * - replaceFrameFields(): thay các trường khung của nhóm `environment` theo bố cục đi kèm.
 * - groupFieldsByTarget() / resolveSingleSource() / resolveMultipleSources(): ánh xạ trường.
 * - normalizeStringList() / mapEnumListToLabels() / ownsField() / mergeExcludedMotifs(): hàm phụ trợ.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : DNA riêng của chất liệu và nhóm đích.
 * - OUTPUT: DNA chuẩn hoặc nhóm đã ghép theo quyền.
 * =====================================================================
 */
class VisualIngredientDnaBridge
{
    /**
     * Các trường khung thuộc nhóm `environment` do ngăn `layout_frame` quản lý;
     * ngăn `background_texture` không được đụng tới để tránh ghi đè khung.
     *
     * @var list<string>
     */
    public const LAYOUT_FRAME_ENVIRONMENT_FIELDS = ['frame_style', 'corner_style', 'layout_split', 'frame_details'];

    /**
     * Bảng quyền đóng góp của từng ngăn chất liệu theo từng nhóm DNA
     * (`all`: trọn nhóm; `only`: chỉ các trường liệt kê; `except`: trừ các trường liệt kê).
     *
     * @var array<string, array<string, array{mode: string, fields?: list<string>}>>
     */
    public const CONTRIBUTION_RULES = [
        VisualIngredientCategory::Typography->value => [
            'typography' => ['mode' => 'all'],
        ],
        VisualIngredientCategory::LayoutFrame->value => [
            'composition' => ['mode' => 'all'],
            'environment' => ['mode' => 'only', 'fields' => self::LAYOUT_FRAME_ENVIRONMENT_FIELDS],
        ],
        VisualIngredientCategory::BackgroundTexture->value => [
            'environment' => ['mode' => 'except', 'fields' => self::LAYOUT_FRAME_ENVIRONMENT_FIELDS],
            'camera'      => ['mode' => 'only', 'fields' => VisualReferenceRole::BACKGROUND_CAMERA_SURFACE_FIELDS],
        ],
        VisualIngredientCategory::ColorPalette->value => [
            'color_mood' => ['mode' => 'all'],
        ],
        VisualIngredientCategory::DecorationMotif->value => [
            'decoration'   => ['mode' => 'all'],
            'illustration' => [
                'mode' => 'only',
                'fields' => ['technique', 'stroke_width', 'stroke_variation', 'fill_style', 'detail_level'],
            ],
        ],
    ];

    /** CHỨC NĂNG: Khởi tạo cầu nối với dịch vụ đọc danh mục DNA ngăn chất liệu. */
    public function __construct(
        private readonly VisualIngredientDnaSchemaService $schema,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Đổi DNA riêng của một ngăn chất liệu sang cấu trúc 8 nhóm chuẩn v2.
     * =====================================================================
     * INPUT : string $category (mã ngăn), array<string, mixed> $ingredientDna.
     * OUTPUT: array<string, mixed> DNA chuẩn v2 với `design_type = null`.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $ingredientDna
     * @return array<string, mixed>
     */
    public function toCanonical(string $category, array $ingredientDna): array
    {
        $rawFields = is_array($ingredientDna['fields'] ?? null) ? $ingredientDna['fields'] : [];
        $grouped = $this->groupFieldsByTarget($category);
        $sections = [];
        $sectionStates = [];

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $mapped = [];
            foreach ($grouped[$section] ?? [] as $targetField => $sources) {
                $value = count($sources) === 1
                    ? $this->resolveSingleSource($sources[0]['def'], $rawFields[$sources[0]['key']] ?? null)
                    : $this->resolveMultipleSources($sources, $rawFields);

                if ($value !== null && $value !== []) {
                    $mapped[$targetField] = $value;
                }
            }

            $sections[$section] = $mapped;
            $sectionStates[$section] = $mapped !== []
                ? VisualStyleDnaAdapter::STATE_APPLICABLE
                : VisualStyleDnaAdapter::STATE_NOT_APPLICABLE;
        }

        $payload = array_merge($sections, [
            'section_states'     => $sectionStates,
            'style_summary'      => is_string($ingredientDna['style_summary'] ?? null) ? $ingredientDna['style_summary'] : '',
            'style_constraints'  => is_string($ingredientDna['style_constraints'] ?? null) ? $ingredientDna['style_constraints'] : '',
            'tag_suggestions'    => is_array($ingredientDna['tag_suggestions'] ?? null) ? array_values($ingredientDna['tag_suggestions']) : [],
            'confidence'         => is_numeric($ingredientDna['confidence'] ?? null) ? (float) $ingredientDna['confidence'] : null,
            'content_exclusions' => is_array($ingredientDna['content_exclusions'] ?? null) ? $ingredientDna['content_exclusions'] : [],
        ]);

        // Phiên bản ở đây là của khuôn 8 nhóm, không phải của danh mục ngăn ('1.0' nghĩa là DNA đời cũ).
        $canonical = VisualStyleDnaAdapter::toCanonicalV2($payload, '2.0', null);
        $canonical['design_type'] = null;

        return $canonical;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chồng `$traits` của chất liệu lên `$current` cho một nhóm DNA
     *            theo đúng phạm vi quyền đóng góp của ngăn.
     * =====================================================================
     * INPUT : ?string $category, string $section, array<string, mixed> $current, array<string, mixed> $traits.
     * OUTPUT: array<string, mixed> dữ liệu nhóm DNA sau khi chồng.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $traits
     * @return array<string, mixed>
     */
    public function applyTraits(?string $category, string $section, array $current, array $traits): array
    {
        $rule = $category !== null ? (self::CONTRIBUTION_RULES[$category][$section] ?? null) : null;
        if ($rule === null) {
            return array_merge($current, $traits);
        }

        $filteredTraits = array_filter(
            $traits,
            fn (int|string $field): bool => $this->ownsField($rule, (string) $field),
            ARRAY_FILTER_USE_KEY,
        );

        if ($filteredTraits === []) {
            return $current;
        }

        $preserved = array_filter(
            $current,
            fn (int|string $field): bool => ! $this->ownsField($rule, (string) $field),
            ARRAY_FILTER_USE_KEY,
        );

        $merged = array_merge($preserved, $filteredTraits);

        if ($section === 'decoration') {
            $excluded = $this->mergeExcludedMotifs($current, $filteredTraits);
            if ($excluded !== []) {
                $merged['excluded_motifs'] = $excluded;
            }
        }

        return $merged;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả các trường ở nhóm khác kéo theo khi chọn ngăn cho `$section`.
     * =====================================================================
     * INPUT : ?string $category, string $section.
     * OUTPUT: array<string, list<string>> (rỗng nếu không kéo theo trường nào).
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @return array<string, list<string>>
     */
    public function companionFields(?string $category, string $section): array
    {
        if ($category === VisualIngredientCategory::LayoutFrame->value && $section === 'composition') {
            return ['environment' => self::LAYOUT_FRAME_ENVIRONMENT_FIELDS];
        }

        return [];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thay các trường khung trong `environment` bằng khung của nguồn
     *            cung cấp bố cục, giữ nguyên phần chất liệu nền.
     * =====================================================================
     * INPUT : array<string, mixed> $dna (DNA 8 nhóm cần sửa), array<string, mixed> $frameDna (DNA của nguồn bố cục).
     * OUTPUT: array<string, mixed> DNA đã thay; trường khung nguồn không có thì bị bỏ.
     * SIDE EFFECT: không.
     * =====================================================================
     *
     * @param  array<string, mixed>  $dna
     * @param  array<string, mixed>  $frameDna
     * @return array<string, mixed>
     */
    public function replaceFrameFields(array $dna, array $frameDna): array
    {
        $frameKeys = array_flip(self::LAYOUT_FRAME_ENVIRONMENT_FIELDS);
        $current = is_array($dna['environment'] ?? null) ? $dna['environment'] : [];
        $frame = array_intersect_key(is_array($frameDna['environment'] ?? null) ? $frameDna['environment'] : [], $frameKeys);
        if ($frame === [] && array_intersect_key($current, $frameKeys) === []) {
            return $dna;
        }

        $dna['environment'] = array_merge(array_diff_key($current, $frameKeys), $frame);
        if ($frame !== []) {
            $dna['section_states'] = is_array($dna['section_states'] ?? null) ? $dna['section_states'] : [];
            $dna['section_states']['environment'] = VisualStyleDnaAdapter::STATE_APPLICABLE;
        }

        return $dna;
    }

    /**
     * CHỨC NĂNG: Gom trường danh mục của ngăn theo `maps_to` (`nhóm.trường`); bỏ qua `maps_to` null.
     *
     * @return array<string, array<string, list<array{key: string, def: array<string, mixed>}>>>
     */
    private function groupFieldsByTarget(string $category): array
    {
        if (! $this->schema->supports($category)) {
            return [];
        }

        $allowedSections = VisualStyleDnaAdapter::allSections();
        $grouped = [];

        foreach ($this->schema->fields($category) as $fieldKey => $definition) {
            $mapsTo = is_array($definition) ? ($definition['maps_to'] ?? null) : null;
            if (! is_string($mapsTo) || ! str_contains($mapsTo, '.')) {
                continue;
            }

            [$targetSection, $targetField] = explode('.', $mapsTo, 2);
            if ($targetField === '' || ! in_array($targetSection, $allowedSections, true)) {
                continue;
            }

            $grouped[$targetSection][$targetField][] = ['key' => (string) $fieldKey, 'def' => $definition];
        }

        return $grouped;
    }

    /** CHỨC NĂNG: Chuyển giá trị theo kiểu. INPUT: Định nghĩa và giá trị. OUTPUT: Giữ nguyên danh sách màu đã chuẩn hóa. */
    private function resolveSingleSource(array $definition, mixed $value): mixed
    {
        return match ((string) ($definition['type'] ?? '')) {
            'color_roles', 'hex_list' => is_array($value) && array_is_list($value) ? $value : null,
            'enum', 'text' => is_string($value) && trim($value) !== '' ? $value : null,
            'boolean'      => is_bool($value) ? $value : null,
            'string_list'  => $this->normalizeStringList($value),
            'enum_list'    => $this->mapEnumListToLabels($value, $definition),
            default        => null,
        };
    }

    /**
     * CHỨC NĂNG: Gộp nhiều trường nguồn cùng đổ về một đích; bỏ cả đích nếu nguồn danh sách rỗng.
     *
     * @param  list<array{key: string, def: array<string, mixed>}>  $sources
     * @param  array<string, mixed>  $rawFields
     * @return list<string>|null
     */
    private function resolveMultipleSources(array $sources, array $rawFields): ?array
    {
        $hasListSource = false;
        $listItems = [];
        $enumLabels = [];

        foreach ($sources as $source) {
            $def = $source['def'];
            $type = (string) ($def['type'] ?? '');
            $value = $rawFields[$source['key']] ?? null;

            if ($type === 'enum_list' || $type === 'string_list') {
                $hasListSource = true;
                $items = $type === 'enum_list'
                    ? $this->mapEnumListToLabels($value, $def)
                    : $this->normalizeStringList($value);
                array_push($listItems, ...$items);
                continue;
            }

            if ($type === 'enum' && is_string($value) && trim($value) !== '') {
                $labels = is_array($def['value_labels'] ?? null) ? $def['value_labels'] : [];
                $enumLabels[] = is_string($labels[$value] ?? null) ? $labels[$value] : $value;
            }
        }

        if ($hasListSource && $listItems === []) {
            return null;
        }

        if ($enumLabels !== []) {
            $listItems[] = implode(', ', $enumLabels);
        }

        return $listItems !== [] ? $listItems : null;
    }

    /** CHỨC NĂNG: Lọc mảng giữ lại các chuỗi không rỗng. @return list<string> */
    private function normalizeStringList(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, static fn (mixed $item): bool => is_string($item) && trim($item) !== ''))
            : [];
    }

    /** CHỨC NĂNG: Đổi danh sách mã `enum_list` sang nhãn tiếng Việt theo `value_labels`. @return list<string> */
    private function mapEnumListToLabels(mixed $value, array $definition): array
    {
        $labels = is_array($definition['value_labels'] ?? null) ? $definition['value_labels'] : [];

        return array_map(
            static fn (string $item): string => is_string($labels[$item] ?? null) ? $labels[$item] : $item,
            $this->normalizeStringList($value),
        );
    }

    /** CHỨC NĂNG: Kiểm tra một trường có thuộc phạm vi quyền đóng góp của quy tắc hay không. */
    private function ownsField(array $rule, string $field): bool
    {
        return match ($rule['mode']) {
            'all'    => true,
            'only'   => in_array($field, $rule['fields'] ?? [], true),
            'except' => ! in_array($field, $rule['fields'] ?? [], true),
            default  => false,
        };
    }

    /** CHỨC NĂNG: Gộp và bỏ trùng `excluded_motifs` giữa Style hiện tại và chất liệu mới. @return list<string> */
    private function mergeExcludedMotifs(array $current, array $incoming): array
    {
        return array_values(array_unique(array_merge(
            $this->normalizeStringList($current['excluded_motifs'] ?? null),
            $this->normalizeStringList($incoming['excluded_motifs'] ?? null),
        )));
    }
}
