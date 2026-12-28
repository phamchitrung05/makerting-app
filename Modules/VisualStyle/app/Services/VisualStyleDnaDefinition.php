<?php

namespace Modules\VisualStyle\Services;

use Modules\VisualStyle\Services\Dna\VisualStyleDnaV2SchemaService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Định nghĩa & tiện ích DNA ảnh (VisualStyleDnaDefinition).
 * =====================================================================
 *
 * - Cung cấp định nghĩa 5 nhóm cốt lõi + facade đầy đủ sang 8 nhóm DNA V2
 *   (`VisualStyleDnaV2SchemaService`): `schema()`, `validateDna()`, `emptyDna()`,
 *   `normalizeDna()`, `hasCoreDna()`, `sectionsV2()`, `schemaV2()`, `validateDnaV2()`,
 *   `normalizeDnaV2()`, `emptyDnaV2()`.
 * - Câu chữ/enum nhóm đọc từ `config('visualstyle.dna_field')` và `dna_v2`.
 * - Chỉ lắp schema & chuẩn hóa dữ liệu — không gọi AI, không ghi DB.
 * =====================================================================
 */
class VisualStyleDnaDefinition
{
    /** CHỨC NĂNG: 5 nhóm DNA cốt lõi theo thứ tự pack hiện hành. */
    public static function sections(): array
    {
        return VisualPromptPack::dnaSections();
    }

    /** CHỨC NĂNG: Định nghĩa chi tiết 1 nhóm DNA (label + fields enum). */
    public static function sectionDefinition(string $section): ?array
    {
        $fields = VisualPromptPack::dict('dna_fields');

        return is_array($fields[$section] ?? null) ? $fields[$section] : null;
    }

    /** CHỨC NĂNG: Enum giá trị cho phép của 1 field trong 1 nhóm (rỗng = tự do). */
    public static function fieldValues(string $section, string $field): array
    {
        $def = self::sectionDefinition($section);

        return (array) ($def['fields'][$field]['values'] ?? []);
    }

    /** CHỨC NĂNG: Danh sách tỷ lệ khung hình hỗ trợ của pack hiện hành. */
    public static function aspectRatios(): array
    {
        return VisualPromptPack::aspectRatios();
    }

    /**
     * CHỨC NĂNG: Dựng JSON Schema strict cho Vision Analyzer (5 nhóm + phụ trợ).
     * Mọi property required + additionalProperties:false theo chuẩn OpenAI strict.
     */
    public static function schema(): array
    {
        $sections = [];

        foreach (self::sections() as $section) {
            $def = self::sectionDefinition($section) ?? ['fields' => []];
            $props = [];

            foreach ($def['fields'] ?? [] as $name => $meta) {
                $values = (array) ($meta['values'] ?? []);
                $description = trim((string) ($meta['hint'] ?? ''));

                if ($name === 'palette_hex') {
                    $fieldSchema = [
                        'type'     => 'array',
                        'items'    => ['type' => 'string', 'pattern' => '^#[0-9A-Fa-f]{6}$'],
                        'minItems' => 3,
                        'maxItems' => 6,
                    ];
                } elseif ($values === []) {
                    $fieldSchema = ['type' => 'string', 'minLength' => 1];
                } else {
                    $fieldSchema = ['type' => 'string', 'enum' => $values];
                }

                if ($description !== '') {
                    $fieldSchema['description'] = $description;
                }

                $props[$name] = $fieldSchema;
            }

            $sections[$section] = self::buildSchemaObject($props);
        }

        return self::buildSchemaObject(array_merge($sections, [
            'subject_rules' => self::buildSchemaObject([
                'preserve' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'maxItems'    => 12,
                    'description' => 'Các cụm ngắn tiếng Việt mô tả đặc điểm cần bảo toàn cho chủ thể mới (vd: Giữ đúng dáng sản phẩm, Giữ rõ logo, Kết cấu da tự nhiên).',
                ],
                'forbidden' => [
                    'type'        => 'array',
                    'items'       => ['type' => 'string'],
                    'maxItems'    => 12,
                    'description' => 'Các cụm ngắn tiếng Việt mô tả lỗi/yếu tố cấm xuất hiện (vd: Không watermark, Không biến dạng bàn tay, Không nền rối).',
                ],
            ]),
            'style_constraints' => [
                'type'        => 'string',
                'description' => '2-3 câu tiếng Việt súc tích (<= 450 ký tự) mô tả chất liệu bề mặt, xử lý sáng tối, mức độ chi tiết và sắc thái thị giác mà không nhắc tới chủ thể ảnh mẫu.',
            ],
            'style_summary' => [
                'type'        => 'string',
                'description' => '1-2 câu tiếng Việt (<= 300 ký tự) mô tả tổng quan hình ảnh và bối cảnh/ngành hàng phù hợp cho ô "Mô tả tổng quan phong cách", không nhắc chủ thể cụ thể trên ảnh mẫu.',
            ],
            'confidence' => [
                'type'        => 'number',
                'minimum'     => 0,
                'maximum'     => 1,
                'description' => 'Điểm độ tin cậy trung thực từ 0.0 đến 1.0 theo độ rõ nét, tính đồng nhất phong cách và tỷ lệ trường không null.',
            ],
            'category_suggestions' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'maxItems'    => 3,
                'description' => '1-3 tên danh mục lớn tiếng Việt phân loại phong cách (ưu tiên chọn từ available_categories nếu khớp, có thể đề xuất danh mục mới nếu chưa có).',
            ],
            'tag_suggestions' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'maxItems'    => 5,
                'description' => 'Tối đa 5 thẻ từ khóa chi tiết bằng tiếng Việt mô tả chất liệu, không khí hoặc ngữ cảnh (ưu tiên chọn từ available_tags nếu khớp, có thể đề xuất thẻ mới).',
            ],
        ]));
    }

    /** CHỨC NĂNG: Dựng 1 object schema strict (required toàn bộ key, cấm additionalProperties). */
    private static function buildSchemaObject(array $fields): array
    {
        return [
            'type'                 => 'object',
            'properties'           => $fields,
            'required'             => array_keys($fields),
            'additionalProperties' => false,
        ];
    }

    /**
     * CHỨC NĂNG: Kiểm tra DNA đầu vào — đủ nhóm bắt buộc + đúng enum + palette_hex + confidence.
     *
     * @return list<string> Mảng thông báo lỗi (rỗng = hợp lệ).
     */
    public static function validateDna(array $dna): array
    {
        $errors = [];

        foreach (self::sections() as $section) {
            $group = $dna[$section] ?? null;
            if (! is_array($group)) {
                $errors[] = "{$section}: thiếu nhóm DNA bắt buộc.";
                continue;
            }

            $def = self::sectionDefinition($section);
            foreach ((array) ($def['fields'] ?? []) as $name => $meta) {
                $value = $group[$name] ?? null;
                if ($value === null) {
                    continue;
                }

                if ($name === 'palette_hex') {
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

                $values = (array) ($meta['values'] ?? []);
                if ($values !== [] && ! in_array($value, $values, true)) {
                    $errors[] = "{$section}.{$name}: '{$value}' không thuộc enum cho phép (" . implode('|', $values) . ').';
                }
            }
        }

        $confidence = $dna['confidence'] ?? null;
        if ($confidence !== null && (! is_numeric($confidence) || $confidence < 0 || $confidence > 1)) {
            $errors[] = 'confidence: phải là số trong khoảng 0.0–1.0.';
        }

        return $errors;
    }

    /** CHỨC NĂNG: DNA rỗng chuẩn (từng field null) cho form khởi tạo. */
    public static function emptyDna(): array
    {
        $dna = [];
        foreach (self::sections() as $section) {
            $def = self::sectionDefinition($section) ?? ['fields' => []];
            $group = [];
            foreach (array_keys((array) ($def['fields'] ?? [])) as $name) {
                $group[$name] = null;
            }
            $dna[$section] = $group;
        }

        $dna['subject_rules'] = ['preserve' => [], 'forbidden' => []];
        $dna['style_constraints'] = '';
        $dna['style_summary'] = '';
        $dna['confidence'] = null;
        $dna['category_suggestions'] = [];
        $dna['tag_suggestions'] = [];
        $dna['taxonomy_suggestion'] = [];

        return $dna;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa DNA trước khi lưu — lọc key lạ, đưa enum sai về null, lọc tối đa 6 hex.
     */
    public static function normalizeDna(array $dna): array
    {
        $clean = [];

        foreach (self::sections() as $section) {
            $group = $dna[$section] ?? null;
            if (! is_array($group)) {
                $clean[$section] = null;
                continue;
            }

            $def = self::sectionDefinition($section) ?? ['fields' => []];
            $cleanGroup = [];

            foreach (array_keys((array) ($def['fields'] ?? [])) as $name) {
                $value = $group[$name] ?? null;
                if ($value === null) {
                    $cleanGroup[$name] = null;
                    continue;
                }

                if ($name === 'palette_hex') {
                    $hexes = [];
                    foreach ((array) $value as $hex) {
                        if (is_string($hex) && preg_match('/^#[0-9A-Fa-f]{6}$/', $hex)) {
                            $hexes[] = strtoupper($hex);
                        }
                        if (count($hexes) >= 6) {
                            break;
                        }
                    }
                    $cleanGroup[$name] = $hexes ?: null;
                    continue;
                }

                $values = (array) ($def['fields'][$name]['values'] ?? []);
                if ($values !== [] && ! in_array($value, $values, true)) {
                    $cleanGroup[$name] = null;
                    continue;
                }

                $cleanGroup[$name] = $value;
            }

            $clean[$section] = $cleanGroup;
        }

        $subjectRules = $dna['subject_rules'] ?? [];
        $clean['subject_rules'] = [
            'preserve' => array_slice(array_filter(
                is_array($subjectRules['preserve'] ?? null) ? $subjectRules['preserve'] : [],
                'is_string',
            ), 0, 12),
            'forbidden' => array_slice(array_filter(
                is_array($subjectRules['forbidden'] ?? null) ? $subjectRules['forbidden'] : [],
                'is_string',
            ), 0, 12),
        ];

        $constraints = $dna['style_constraints'] ?? '';
        $clean['style_constraints'] = is_string($constraints) ? mb_substr(trim($constraints), 0, 500) : '';

        $summary = $dna['style_summary'] ?? '';
        $clean['style_summary'] = is_string($summary) ? mb_substr(trim($summary), 0, 500) : '';

        $confidence = $dna['confidence'] ?? null;
        $clean['confidence'] = is_numeric($confidence)
            ? round((float) min(max((float) $confidence, 0.0), 1.0), 2)
            : null;

        $clean['category_suggestions'] = self::cleanStringList($dna['category_suggestions'] ?? [], 3);
        $clean['tag_suggestions'] = self::cleanStringList($dna['tag_suggestions'] ?? [], 5);

        $legacySuggestions = self::cleanStringList($dna['taxonomy_suggestion'] ?? [], 5);
        $clean['taxonomy_suggestion'] = $legacySuggestions !== []
            ? $legacySuggestions
            : array_slice(array_values(array_unique(array_merge(
                $clean['category_suggestions'],
                $clean['tag_suggestions'],
            ))), 0, 5);

        return $clean;
    }

    /** @return list<string> Lọc mảng chuỗi non-empty, trim và khử trùng. */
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

    /**
     * CHỨC NĂNG: Kiểm tra DNA có ít nhất 1 thông số trong 8 phân vùng DNA không.
     * Dùng để chặn kích hoạt (`status = active`) khi toàn bộ nhóm DNA đều rỗng.
     */
    public static function hasCoreDna(?array $dna): bool
    {
        if (! is_array($dna) || $dna === []) {
            return false;
        }

        foreach (self::sectionsV2() as $section) {
            $group = $dna[$section] ?? null;
            if (! is_array($group)) {
                continue;
            }

            foreach ($group as $value) {
                if ((is_array($value) && $value !== [])
                    || (is_bool($value) && $value === true)
                    || (is_string($value) && trim($value) !== '')) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string> Danh sách 8 nhóm DNA V2 theo thứ tự chuẩn. */
    public static function sectionsV2(): array
    {
        return VisualStyleDnaAdapter::allSections();
    }

    /** @return array<string, array{label: string, fields: array<string, mixed>}> */
    public static function fieldCatalogV2(): array
    {
        return VisualStyleDnaV2SchemaService::fieldCatalogV2();
    }

    /** @return array<string, mixed> */
    public static function designTypePresets(): array
    {
        return (array) config('visualstyle.dna_v2.design_type_presets', []);
    }

    /** @return array<string, mixed> */
    public static function subjectRuleRoles(): array
    {
        return (array) config('visualstyle.dna_v2.subject_rule_roles', []);
    }

    /** @return array<string, mixed> */
    public static function emptyDnaV2(string $designType = 'product_photo'): array
    {
        return VisualStyleDnaV2SchemaService::emptyDnaV2($designType);
    }

    /** @param array<string, mixed> $dna @return list<string> */
    public static function validateDnaV2(array $dna): array
    {
        return VisualStyleDnaV2SchemaService::validateDnaV2($dna);
    }

    /** @return array<string, mixed> */
    public static function schemaV2(): array
    {
        return VisualStyleDnaV2SchemaService::schemaV2();
    }

    /** @param array<string, mixed> $raw @return array<string, mixed> */
    public static function normalizeDnaV2(array $raw, ?string $designType = null): array
    {
        return VisualStyleDnaV2SchemaService::normalizeDnaV2($raw, $designType);
    }

    /** CHỨC NĂNG: Kiểm tra tỷ lệ khung hình có thuộc danh sách hỗ trợ không. */
    public static function isValidAspectRatio(string $ratio): bool
    {
        return in_array($ratio, self::aspectRatios(), true);
    }
}
