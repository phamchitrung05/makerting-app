<?php

namespace Modules\VisualStyle\Services\Dna;

use Modules\VisualStyle\Services\VisualPromptPack;
use Modules\VisualStyle\Services\VisualStyleDnaAdapter;
use Modules\VisualStyle\Services\VisualStyleDnaDefinition;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Engine Schema, Validate & Normalize **8 DNA V2**
 * (`VisualStyleDnaV2SchemaService`), tách khỏi `VisualStyleDnaDefinition`
 * để giữ mỗi Service gọn `< 450` dòng theo chuẩn kiến trúc.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - fieldCatalogV2(): gộp 5 nhóm gốc + trường mở rộng 2D + 3 nhóm mới.
 * - emptyDnaV2(): dựng DNA rỗng chuẩn 8 nhóm (`unset`).
 * - validateDnaV2(): kiểm tra hợp lệ 8 DNA + xung đột họa tiết.
 * - schemaV2(): dựng JSON Schema strict 8 DNA + `content_exclusions` cho Vision AI.
 * - normalizeDnaV2(): chuẩn hóa payload 8 DNA từ AI/form về dạng canonical V2.
 * =====================================================================
 */
class VisualStyleDnaV2SchemaService
{
    /**
     * CHỨC NĂNG: Gộp từ điển 5 nhóm gốc (`dna_field.php`) với trường mở rộng 2D & 3 nhóm V2.
     *
     * @return array<string, array{label: string, fields: array<string, mixed>}>
     */
    public static function fieldCatalogV2(): array
    {
        $legacy = VisualPromptPack::dnaFields();
        $v2Labels = (array) config('visualstyle.dna_v2.section_labels', []);
        $extended = (array) config('visualstyle.dna_v2.extended_fields', []);
        $newSections = (array) config('visualstyle.dna_v2.new_sections', []);

        $merged = [];
        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            if (isset($legacy[$section]) && is_array($legacy[$section])) {
                $merged[$section] = [
                    'label'        => (string) ($v2Labels[$section] ?? $legacy[$section]['label'] ?? $section),
                    'legacy_label' => (string) ($legacy[$section]['label'] ?? $section),
                    'is_new_v2'    => false,
                    'fields'       => array_merge((array) ($legacy[$section]['fields'] ?? []), (array) ($extended[$section] ?? [])),
                ];
            } elseif (isset($newSections[$section]) && is_array($newSections[$section])) {
                $merged[$section] = [
                    'label'        => (string) ($v2Labels[$section] ?? $newSections[$section]['label'] ?? $section),
                    'legacy_label' => null,
                    'is_new_v2'    => true,
                    'fields'       => (array) ($newSections[$section]['fields'] ?? []),
                ];
            }
        }

        return $merged;
    }

    /** @return array<string, mixed> */
    public static function emptyDnaV2(string $designType = 'product_photo'): array
    {
        $dna = VisualStyleDnaDefinition::emptyDna();
        $states = [];
        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $dna[$section] = $dna[$section] ?? [];
            $states[$section] = VisualStyleDnaAdapter::STATE_UNSET;
        }
        $dna['schema_version'] = '2.0';
        $dna['design_type'] = $designType;
        $dna['section_states'] = $states;
        $dna['content_exclusions'] = [];
        $dna['subject_rules']['roles'] = [];

        return $dna;
    }

    /**
     * CHỨC NĂNG: Kiểm tra hợp lệ DNA V2 (chấp nhận `unset`/null và bắt xung đột họa tiết).
     *
     * @param  array<string, mixed>  $dna
     * @return list<string>
     */
    public static function validateDnaV2(array $dna): array
    {
        $errors = [];
        $catalog = self::fieldCatalogV2();

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $group = $dna[$section] ?? null;
            if ($group === null) {
                continue;
            }
            if (! is_array($group)) {
                $errors[] = "{$section}: phải là object.";
                continue;
            }

            foreach ((array) ($catalog[$section]['fields'] ?? []) as $field => $meta) {
                $value = $group[$field] ?? null;
                if ($value === null || $value === '' || $value === []) {
                    continue;
                }
                if ($field === 'palette_hex') {
                    if (! is_array($value)) {
                        $errors[] = "{$section}.palette_hex: phải là mảng mã hex.";
                        continue;
                    }
                    foreach ($value as $hex) {
                        if (! is_string($hex) || ! preg_match('/^#[0-9A-Fa-f]{6}$/', $hex)) {
                            $errors[] = "{$section}.palette_hex: '{$hex}' không đúng định dạng #RRGGBB.";
                        }
                    }
                    continue;
                }
                if (($meta['type'] ?? null) === 'hex' && (! is_string($value) || ! preg_match('/^#[0-9A-Fa-f]{6}$/', $value))) {
                    $errors[] = "{$section}.{$field}: '{$value}' không đúng định dạng #RRGGBB.";
                    continue;
                }
                $values = (array) ($meta['values'] ?? []);
                if ($values !== [] && ! in_array($value, $values, true)) {
                    $errors[] = "{$section}.{$field}: '{$value}' không thuộc danh sách hợp lệ.";
                }
            }
        }

        if (is_array($dna['decoration'] ?? null)) {
            $conflicts = VisualStyleDnaAdapter::detectDecorationConflicts($dna['decoration']);
            if ($conflicts !== []) {
                $errors[] = 'decoration: họa tiết vừa bắt buộc vừa bị loại trừ (' . implode(', ', $conflicts) . ').';
            }
        }

        $confidence = $dna['confidence'] ?? null;
        if ($confidence !== null && (! is_numeric($confidence) || $confidence < 0 || $confidence > 1)) {
            $errors[] = 'confidence: phải là số trong khoảng 0.0–1.0.';
        }

        return $errors;
    }

    /**
     * CHỨC NĂNG: Dựng JSON Schema 8 DNA V2 strict cho Vision Analyzer.
     *
     * @return array<string, mixed>
     */
    public static function schemaV2(): array
    {
        $catalog = self::fieldCatalogV2();
        $sectionsProps = [];

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $props = [];
            foreach ((array) ($catalog[$section]['fields'] ?? []) as $name => $meta) {
                $type = $meta['type'] ?? null;
                $values = (array) ($meta['values'] ?? []);

                if ($name === 'palette_hex' || in_array($type, ['string_list'], true)) {
                    $fieldSchema = ['type' => ['array', 'null'], 'items' => ['type' => 'string']];
                } elseif ($type === 'boolean') {
                    $fieldSchema = ['type' => ['boolean', 'null']];
                } elseif (in_array($type, ['object', 'color_roles', 'typography_roles'], true)) {
                    continue;
                } elseif ($values !== []) {
                    $fieldSchema = ['type' => ['string', 'null'], 'enum' => array_values(array_unique(array_merge($values, [null])))];
                } else {
                    $fieldSchema = ['type' => ['string', 'null']];
                }

                $hint = trim((string) ($meta['hint'] ?? ''));
                if ($hint !== '') {
                    $fieldSchema['description'] = $hint;
                }
                $props[$name] = $fieldSchema;
            }
            $sectionsProps[$section] = self::objectSchema($props);
        }

        $stateProps = [];
        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $stateProps[$section] = [
                'type' => 'string',
                'enum' => [VisualStyleDnaAdapter::STATE_APPLICABLE, VisualStyleDnaAdapter::STATE_UNSET, VisualStyleDnaAdapter::STATE_NOT_APPLICABLE],
            ];
        }

        return self::objectSchema(array_merge($sectionsProps, [
            'section_states' => self::objectSchema($stateProps),
            'subject_rules'  => self::objectSchema([
                'preserve'  => ['type' => 'array', 'items' => ['type' => 'string']],
                'forbidden' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
            'content_exclusions' => self::objectSchema([
                'brand_names'           => ['type' => 'array', 'items' => ['type' => 'string']],
                'product_names'         => ['type' => 'array', 'items' => ['type' => 'string']],
                'contact_info'          => ['type' => 'array', 'items' => ['type' => 'string']],
                'characters_or_mascots' => ['type' => 'array', 'items' => ['type' => 'string']],
                'sample_text'           => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
            'style_constraints' => ['type' => 'string'],
            'style_summary'     => ['type' => 'string'],
            'confidence'        => ['type' => 'number'],
            'category_suggestions' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'description' => '1-3 tên danh mục tiếng Việt tự đặt theo những gì nhìn thấy; chỉ dùng tên trong available_categories khi mô tả đúng ảnh, không đoán ngành hàng khi ảnh không cho thấy rõ.',
            ],
            'tag_suggestions' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'description' => 'Tối đa 5 thẻ từ khóa chi tiết bằng tiếng Việt tự đặt theo những gì nhìn thấy; chỉ dùng tên trong available_tags khi mô tả đúng ảnh, không đoán ngành hàng khi ảnh không cho thấy rõ.',
            ],
        ]));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa payload 8 DNA V2 từ Vision AI / form về cấu trúc canonical V2.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalizeDnaV2(array $raw, ?string $designType = null): array
    {
        $catalog = self::fieldCatalogV2();
        $normalized = [];

        foreach (VisualStyleDnaAdapter::allSections() as $section) {
            $group = is_array($raw[$section] ?? null) ? $raw[$section] : [];
            $cleanGroup = [];

            foreach ((array) ($catalog[$section]['fields'] ?? []) as $field => $meta) {
                $val = $group[$field] ?? null;
                if ($val === null || $val === '') {
                    continue;
                }
                if ($field === 'palette_hex') {
                    $hexes = [];
                    foreach ((array) $val as $h) {
                        if (is_string($h) && preg_match('/^#[0-9A-Fa-f]{6}$/', trim($h))) {
                            $hexes[] = strtoupper(trim($h));
                        }
                        if (count($hexes) >= 6) {
                            break;
                        }
                    }
                    if ($hexes !== []) {
                        $cleanGroup[$field] = array_values(array_unique($hexes));
                    }
                    continue;
                }
                $type = $meta['type'] ?? null;
                if ($type === 'string_list') {
                    $list = self::cleanStringList($val, 12);
                    if ($list !== []) {
                        $cleanGroup[$field] = $list;
                    }
                } elseif ($type === 'boolean') {
                    $cleanGroup[$field] = (bool) $val;
                } elseif ($type === 'hex') {
                    if (is_string($val) && preg_match('/^#[0-9A-Fa-f]{6}$/', trim($val))) {
                        $cleanGroup[$field] = strtoupper(trim($val));
                    }
                } elseif (in_array($type, ['object', 'color_roles', 'typography_roles'], true)) {
                    if (is_array($val) && $val !== []) {
                        $cleanGroup[$field] = $val;
                    }
                } else {
                    $values = (array) ($meta['values'] ?? []);
                    if ($values !== []) {
                        if (in_array($val, $values, true)) {
                            $cleanGroup[$field] = $val;
                        }
                    } elseif (is_string($val) && trim($val) !== '') {
                        $cleanGroup[$field] = trim($val);
                    }
                }
            }
            $normalized[$section] = $cleanGroup;
        }

        $sr = is_array($raw['subject_rules'] ?? null) ? $raw['subject_rules'] : [];
        $normalized['subject_rules'] = [
            'preserve'  => self::cleanStringList($sr['preserve'] ?? [], 12),
            'forbidden' => self::cleanStringList($sr['forbidden'] ?? [], 12),
        ];
        if (is_array($sr['roles'] ?? null)) {
            $normalized['subject_rules']['roles'] = $sr['roles'];
        }

        $excl = is_array($raw['content_exclusions'] ?? null) ? $raw['content_exclusions'] : [];
        $normalized['content_exclusions'] = [
            'brand_names'           => self::cleanStringList($excl['brand_names'] ?? [], 10),
            'product_names'         => self::cleanStringList($excl['product_names'] ?? [], 10),
            'contact_info'          => self::cleanStringList($excl['contact_info'] ?? [], 10),
            'characters_or_mascots' => self::cleanStringList($excl['characters_or_mascots'] ?? [], 10),
            'sample_text'           => self::cleanStringList($excl['sample_text'] ?? [], 20),
        ];

        $normalized['style_constraints'] = is_string($raw['style_constraints'] ?? null) ? mb_substr(trim($raw['style_constraints']), 0, 500) : '';
        $normalized['style_summary'] = is_string($raw['style_summary'] ?? null) ? mb_substr(trim($raw['style_summary']), 0, 500) : '';
        $normalized['confidence'] = is_numeric($raw['confidence'] ?? null) ? round((float) min(max((float) $raw['confidence'], 0.0), 1.0), 3) : null;
        $normalized['category_suggestions'] = self::cleanStringList($raw['category_suggestions'] ?? [], 3);
        $normalized['tag_suggestions'] = self::cleanStringList($raw['tag_suggestions'] ?? [], 5);
        $legacySuggestions = self::cleanStringList($raw['taxonomy_suggestion'] ?? [], 5);
        $normalized['taxonomy_suggestion'] = $legacySuggestions !== []
            ? $legacySuggestions
            : array_slice(array_values(array_unique(array_merge(
                $normalized['category_suggestions'],
                $normalized['tag_suggestions'],
            ))), 0, 5);
        $normalized['schema_version'] = '2.0';
        if (is_string($designType) && $designType !== '') {
            $normalized['design_type'] = $designType;
        }
        if (is_array($raw['section_states'] ?? null)) {
            $normalized['section_states'] = $raw['section_states'];
        }

        return VisualStyleDnaAdapter::toCanonicalV2($normalized, '2.0', $designType);
    }

    /** @param array<string, mixed> $fields @return array<string, mixed> */
    private static function objectSchema(array $fields): array
    {
        return [
            'type'                 => 'object',
            'properties'           => $fields,
            'required'             => array_keys($fields),
            'additionalProperties' => false,
        ];
    }

    /** @return list<string> */
    private static function cleanStringList(mixed $items, int $limit): array
    {
        $out = [];
        foreach (is_array($items) ? $items : [] as $item) {
            if (! is_string($item)) {
                continue;
            }
            $trimmed = trim($item);
            if ($trimmed === '' || in_array($trimmed, $out, true)) {
                continue;
            }
            $out[] = $trimmed;
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }
}
