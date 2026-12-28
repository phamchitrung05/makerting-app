<?php

namespace Modules\VisualStyle\Services;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Định nghĩa & tiện ích DNA ảnh 5 nhóm (VisualStyleDnaDefinition).
 * =====================================================================
 *
 * - `sections()`      — 5 nhóm DNA bắt buộc theo thứ tự pack.
 * - `schema()`        — JSON Schema strict cho `executeStructured` (analyzer
 *   trả 5 nhóm + subject_rules + style_constraints + confidence +
 *   taxonomy_suggestion). Build bằng `VisualPromptPack::objectSchema`.
 * - `validateDna()`   — kiểm tra DNA đầu vào: đủ 5 nhóm, đúng enum giá trị
 *   cho phép; trả mảng lỗi (rỗng = hợp lệ).
 * - `emptyDna()`      — DNA rỗng chuẩn (từng nhóm null) cho form tạo tay.
 * - `fieldValues()`   — enum giá trị cho phép của 1 field trong nhóm.
 *
 * Câu chữ/mô tả nhóm đọc từ `config('visualstyle.dna_field')` (qua
 * `VisualPromptPack::dnaFields()` / `dict('dna_fields')`) — nguồn duy nhất của
 * định nghĩa enum; class này chỉ lắp schema + validate.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : mảng dna_json (từ AI hoặc form người dùng).
 * - OUTPUT: schema/DTO/validate result — không gọi AI, không ghi DB.
 * =====================================================================
 */
class VisualStyleDnaDefinition
{
    /* =====================================================================
     * DANH MỤC NHÓM & FIELD
     * ===================================================================== */

    /**
     * =====================================================================
     * CHỨC NĂNG: 5 nhóm DNA bắt buộc theo thứ tự pack hiện hành.
     * =====================================================================
     * INPUT: không. OUTPUT: string[] (composition, camera, lighting,
     * environment, color_mood).
     * =====================================================================
     */
    public static function sections(): array
    {
        return VisualPromptPack::dnaSections();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Định nghĩa chi tiết 1 nhóm DNA (label + fields enum).
     * =====================================================================
     * INPUT: string $section. OUTPUT: ?array (null nếu nhóm không khai báo).
     * =====================================================================
     */
    public static function sectionDefinition(string $section): ?array
    {
        $fields = VisualPromptPack::dict('dna_fields');

        return is_array($fields[$section] ?? null) ? $fields[$section] : null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Enum giá trị cho phép của 1 field trong 1 nhóm.
     * =====================================================================
     * INPUT: string $section (vd 'composition'), string $field (vd 'camera_angle').
     * OUTPUT: string[] — rỗng = field tự do (chuỗi/mảng, không enum).
     * =====================================================================
     */
    public static function fieldValues(string $section, string $field): array
    {
        $def = self::sectionDefinition($section);

        return (array) ($def['fields'][$field]['values'] ?? []);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tỷ lệ khung hình hỗ trợ của pack hiện hành.
     * =====================================================================
     * INPUT: không. OUTPUT: string[].
     * =====================================================================
     */
    public static function aspectRatios(): array
    {
        return VisualPromptPack::aspectRatios();
    }

    /* =====================================================================
     * JSON SCHEMA CHO ANALYZER
     * ===================================================================== */

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng JSON Schema strict cho output của Vision Analyzer.
     * =====================================================================
     * Chi tiết triển khai:
     * - 5 nhóm DNA là object có các field enum/tự do theo pack dna_fields.
     * - subject_rules: object {preserve: string[], forbidden: string[]}.
     * - style_constraints: string (<= 500 ký tự).
     * - confidence: number 0..1.
     * - taxonomy_suggestion: string[] tối đa 5 phần tử.
     * - Mọi property required + additionalProperties:false (OpenAI strict).
     *
     * INPUT: không. OUTPUT: array JSON Schema object gốc.
     * =====================================================================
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
                    // Mảng mã hex — bắt buộc 3–6 mã #RRGGBB khi AI giải mã.
                    $fieldSchema = [
                        'type'     => 'array',
                        'items'    => ['type' => 'string', 'pattern' => '^#[0-9A-Fa-f]{6}$'],
                        'minItems' => 3,
                        'maxItems' => 6,
                    ];
                } elseif ($values === []) {
                    // Field tự do (vd backdrop) — bắt buộc chuỗi không rỗng khi AI giải mã.
                    $fieldSchema = [
                        'type'      => 'string',
                        'minLength' => 1,
                    ];
                } else {
                    // Field enum — bắt buộc chọn đúng 1 giá trị trong danh sách (không trả null).
                    $fieldSchema = [
                        'type' => 'string',
                        'enum' => $values,
                    ];
                }

                if ($description !== '') {
                    $fieldSchema['description'] = $description;
                }

                $props[$name] = $fieldSchema;
            }

            $sections[$section] = self::buildSchemaObject($props);
        }

        return self::buildSchemaObject(array_merge($sections, [
            'subject_rules'       => self::buildSchemaObject([
                'preserve'  => [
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
            'style_constraints'   => [
                'type'        => 'string',
                'description' => '2-3 câu tiếng Việt súc tích (<= 450 ký tự) mô tả chất liệu bề mặt, xử lý sáng tối, mức độ chi tiết và sắc thái thị giác mà không nhắc tới chủ thể ảnh mẫu.',
            ],
            'style_summary'       => [
                'type'        => 'string',
                'description' => '1-2 câu tiếng Việt (<= 300 ký tự) mô tả tổng quan hình ảnh và bối cảnh/ngành hàng phù hợp cho ô "Mô tả tổng quan phong cách", không nhắc chủ thể cụ thể trên ảnh mẫu.',
            ],
            'confidence'           => [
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
            'tag_suggestions'      => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'maxItems'    => 5,
                'description' => 'Tối đa 5 thẻ từ khóa chi tiết bằng tiếng Việt mô tả chất liệu, không khí hoặc ngữ cảnh (ưu tiên chọn từ available_tags nếu khớp, có thể đề xuất thẻ mới).',
            ],
        ]));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng 1 object schema strict (helper nội bộ).
     * =====================================================================
     * INPUT: array $fields — map tên → property schema.
     * OUTPUT: array schema object + allOf minProperties để ép đủ key.
     * =====================================================================
     */
    private static function buildSchemaObject(array $fields): array
    {
        return [
            'type'                 => 'object',
            'properties'           => $fields,
            'required'             => array_keys($fields),
            'additionalProperties' => false,
        ];
    }

    /* =====================================================================
     * VALIDATE & DNA RỖNG
     * ===================================================================== */

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra DNA đầu vào — đủ 5 nhóm + đúng enum giá trị.
     * =====================================================================
     * Chi tiết triển khai:
     * - Nhóm thiếu hoặc không phải object → lỗi '<section>_missing'.
     * - Field enum có giá trị ngoài danh sách pack → lỗi '<section>.<field>'.
     * - palette_hex sai format hex → lỗi 'palette_hex'.
     * - confidence ngoài 0..1 → lỗi 'confidence'.
     * - Trả mảng message lỗi; RỖNG = hợp lệ.
     *
     * INPUT: array $dna — dna_json cần kiểm tra (từ AI hoặc form).
     * OUTPUT: array<string> — lỗi theo dạng 'nhóm.field: mô tả'.
     * =====================================================================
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
                    continue; // null = không đoán — hợp lệ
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
                    $errors[] = "{$section}.{$name}: '{$value}' không thuộc enum cho phép ("
                        .implode('|', $values).').';
                }
            }
        }

        // confidence 0..1 (nếu có).
        $confidence = $dna['confidence'] ?? null;
        if ($confidence !== null && (! is_numeric($confidence) || $confidence < 0 || $confidence > 1)) {
            $errors[] = 'confidence: phải là số trong khoảng 0.0–1.0.';
        }

        return $errors;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: DNA rỗng chuẩn — từng nhóm null (cho form tạo tay).
     * =====================================================================
     * INPUT: không.
     * OUTPUT: array<string,mixed> — 5 nhóm với mọi field null.
     * =====================================================================
     */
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
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa DNA trước khi lưu — lọc key lạ, bỏ giá trị sai.
     * =====================================================================
     * Chi tiết triển khai:
     * - Chỉ giữ 5 nhóm + 4 phụ trợ (subject_rules, style_constraints,
     *   confidence, taxonomy_suggestion).
     * - Trong mỗi nhóm chỉ giữ field khai báo trong pack; giá trị ngoài enum
     *   → null (không ném lỗi — lưu phần tốt nhất AI trả về).
     * - palette_hex lọc chỉ giữ mã hex hợp lệ, tối đa 6.
     *
     * INPUT: array $dna — dna_json thô từ AI.
     * OUTPUT: array dna đã chuẩn hóa (an toàn để ghi dna_json).
     * =====================================================================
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

        // Phụ trợ.
        $subjectRules = $dna['subject_rules'] ?? [];
        $clean['subject_rules'] = [
            'preserve'  => array_slice(array_filter(
                is_array($subjectRules['preserve'] ?? null) ? $subjectRules['preserve'] : [],
                'is_string',
            ), 0, 12),
            'forbidden' => array_slice(array_filter(
                is_array($subjectRules['forbidden'] ?? null) ? $subjectRules['forbidden'] : [],
                'is_string',
            ), 0, 12),
        ];

        $constraints = $dna['style_constraints'] ?? '';
        $clean['style_constraints'] = is_string($constraints)
            ? mb_substr(trim($constraints), 0, 500)
            : '';

        $summary = $dna['style_summary'] ?? '';
        $clean['style_summary'] = is_string($summary)
            ? mb_substr(trim($summary), 0, 500)
            : '';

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

    /**
     * CHỨC NĂNG: Lọc mảng chuỗi non-empty, trim khoảng trắng và giới hạn độ dài.
     *
     * @return list<string>
     */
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
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra DNA có ít nhất 1 thông số trong 5 phân vùng lõi không.
     * =====================================================================
     * Dùng để chặn kích hoạt (`status = active`) khi cả 5 phân vùng DNA
     * (`composition`, `camera`, `lighting`, `environment`, `color_mood`)
     * đều hoàn toàn rỗng.
     *
     * INPUT: ?array $dna.
     * OUTPUT: bool — true nếu có ít nhất 1 trường khác rỗng.
     * =====================================================================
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
                if (is_array($value) && $value !== []) {
                    return true;
                }
                if (is_bool($value) && $value === true) {
                    return true;
                }
                if (is_string($value) && trim($value) !== '') {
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

    /**
     * CHỨC NĂNG: Gộp từ điển 5 nhóm gốc (`dna_field.php`) với các trường mở rộng 2D
     * và 3 nhóm DNA mới (`dna_v2.php`) để UI/API đọc 1 nguồn duy nhất.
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
        foreach (self::sectionsV2() as $section) {
            if (isset($legacy[$section]) && is_array($legacy[$section])) {
                $fields = array_merge(
                    (array) ($legacy[$section]['fields'] ?? []),
                    (array) ($extended[$section] ?? []),
                );
                $merged[$section] = [
                    'label'        => (string) ($v2Labels[$section] ?? $legacy[$section]['label'] ?? $section),
                    'legacy_label' => (string) ($legacy[$section]['label'] ?? $section),
                    'is_new_v2'    => false,
                    'fields'       => $fields,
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
    public static function designTypePresets(): array
    {
        return (array) config('visualstyle.dna_v2.design_type_presets', []);
    }

    /** @return array<string, mixed> */
    public static function subjectRuleRoles(): array
    {
        return (array) config('visualstyle.dna_v2.subject_rule_roles', []);
    }

    /**
     * CHỨC NĂNG: Dựng DNA rỗng chuẩn 8 nhóm V2 (3 nhóm mới mặc định `unset`).
     *
     * @return array<string, mixed>
     */
    public static function emptyDnaV2(string $designType = 'product_photo'): array
    {
        $dna = self::emptyDna();
        $states = [];

        foreach (self::sectionsV2() as $section) {
            if (! isset($dna[$section])) {
                $dna[$section] = [];
            }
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
     * CHỨC NĂNG: Kiểm tra hợp lệ DNA V2 (chấp nhận cả `unset`/null cho 3 nhóm mới
     * và phát hiện xung đột `decoration.required_motifs` ∩ `excluded_motifs`).
     *
     * @param  array<string, mixed>  $dna
     * @return list<string>
     */
    public static function validateDnaV2(array $dna): array
    {
        $errors = [];
        $catalog = self::fieldCatalogV2();

        foreach (self::sectionsV2() as $section) {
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
     * CHỨC NĂNG: Dựng JSON Schema 8 DNA V2 cho Vision Analyzer (giữ nguyên
     * `schema()` v1 để tương thích ngược). Dùng `anyOf: [enum, null]` hoặc
     * `type: [string, null]` để Vision AI trả `null` trung thực khi nhóm không
     * áp dụng (vd: không có chữ / không có nhân vật / ảnh 2D phẳng).
     *
     * @return array<string, mixed>
     */
    public static function schemaV2(): array
    {
        $catalog = self::fieldCatalogV2();
        $sectionsProps = [];

        foreach (self::sectionsV2() as $section) {
            $fields = (array) ($catalog[$section]['fields'] ?? []);
            $props = [];

            foreach ($fields as $name => $meta) {
                $hint = trim((string) ($meta['hint'] ?? ''));
                $type = $meta['type'] ?? null;
                $values = (array) ($meta['values'] ?? []);

                if ($name === 'palette_hex') {
                    $fieldSchema = [
                        'type'  => ['array', 'null'],
                        'items' => ['type' => 'string'],
                    ];
                } elseif (in_array($type, ['string_list'], true)) {
                    $fieldSchema = [
                        'type'  => ['array', 'null'],
                        'items' => ['type' => 'string'],
                    ];
                } elseif ($type === 'boolean') {
                    $fieldSchema = ['type' => ['boolean', 'null']];
                } elseif (in_array($type, ['object', 'color_roles', 'typography_roles'], true)) {
                    // Bỏ qua object lồng quá sâu trong strict schema; sẽ hợp nhất riêng từ Python/form.
                    continue;
                } elseif ($values !== []) {
                    $fieldSchema = [
                        'type' => ['string', 'null'],
                        'enum' => array_values(array_unique(array_merge($values, [null]))),
                    ];
                } else {
                    $fieldSchema = ['type' => ['string', 'null']];
                }

                if ($hint !== '') {
                    $fieldSchema['description'] = $hint;
                }
                $props[$name] = $fieldSchema;
            }

            $sectionsProps[$section] = self::buildSchemaObject($props);
        }

        $stateProps = [];
        foreach (self::sectionsV2() as $section) {
            $stateProps[$section] = [
                'type' => 'string',
                'enum' => [
                    VisualStyleDnaAdapter::STATE_APPLICABLE,
                    VisualStyleDnaAdapter::STATE_UNSET,
                    VisualStyleDnaAdapter::STATE_NOT_APPLICABLE,
                ],
            ];
        }

        return self::buildSchemaObject(array_merge($sectionsProps, [
            'section_states' => self::buildSchemaObject($stateProps),
            'subject_rules'  => self::buildSchemaObject([
                'preserve'  => ['type' => 'array', 'items' => ['type' => 'string']],
                'forbidden' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
            'content_exclusions' => self::buildSchemaObject([
                'brand_names' => ['type' => 'array', 'items' => ['type' => 'string']],
                'product_names' => ['type' => 'array', 'items' => ['type' => 'string']],
                'contact_info' => ['type' => 'array', 'items' => ['type' => 'string']],
                'characters_or_mascots' => ['type' => 'array', 'items' => ['type' => 'string']],
                'sample_text' => ['type' => 'array', 'items' => ['type' => 'string']],
            ]),
            'style_constraints' => ['type' => 'string'],
            'style_summary'     => ['type' => 'string'],
            'confidence'        => ['type' => 'number'],
        ]));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa payload 8 DNA V2 từ Vision AI — lọc enum sai thành null,
     * giữ nguyên `subject_rules` độc lập và bảo toàn `content_exclusions`.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    public static function normalizeDnaV2(array $raw, ?string $designType = null): array
    {
        $catalog = self::fieldCatalogV2();
        $normalized = [];

        foreach (self::sectionsV2() as $section) {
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
                    continue;
                }

                if ($type === 'boolean') {
                    $cleanGroup[$field] = (bool) $val;
                    continue;
                }

                if ($type === 'hex') {
                    if (is_string($val) && preg_match('/^#[0-9A-Fa-f]{6}$/', trim($val))) {
                        $cleanGroup[$field] = strtoupper(trim($val));
                    }
                    continue;
                }

                if (in_array($type, ['object', 'color_roles', 'typography_roles'], true)) {
                    if (is_array($val) && $val !== []) {
                        $cleanGroup[$field] = $val;
                    }
                    continue;
                }

                $values = (array) ($meta['values'] ?? []);
                if ($values !== []) {
                    if (in_array($val, $values, true)) {
                        $cleanGroup[$field] = $val;
                    }
                    continue;
                }

                if (is_string($val) && trim($val) !== '') {
                    $cleanGroup[$field] = trim($val);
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

        $normalized['style_constraints'] = is_string($raw['style_constraints'] ?? null)
            ? mb_substr(trim($raw['style_constraints']), 0, 500)
            : '';
        $normalized['style_summary'] = is_string($raw['style_summary'] ?? null)
            ? mb_substr(trim($raw['style_summary']), 0, 500)
            : '';
        $normalized['confidence'] = is_numeric($raw['confidence'] ?? null)
            ? round((float) min(max((float) $raw['confidence'], 0.0), 1.0), 3)
            : null;
        $normalized['schema_version'] = '2.0';
        if (is_string($designType) && $designType !== '') {
            $normalized['design_type'] = $designType;
        }
        if (is_array($raw['section_states'] ?? null)) {
            $normalized['section_states'] = $raw['section_states'];
        }

        return VisualStyleDnaAdapter::toCanonicalV2($normalized, '2.0', $designType);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra tỷ lệ khung hình có thuộc hỗ trợ không.
     * =====================================================================
     * INPUT: string $ratio. OUTPUT: bool.
     * =====================================================================
     */
    public static function isValidAspectRatio(string $ratio): bool
    {
        return in_array($ratio, self::aspectRatios(), true);
    }
}
