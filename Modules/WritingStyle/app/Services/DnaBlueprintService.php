<?php

namespace Modules\WritingStyle\Services;

use InvalidArgumentException;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ máy đọc & vận hành Blueprint DNA duy nhất
 * (`Modules/WritingStyle/config/dna_blueprint.php`).
 * =====================================================================
 *
 * Biến cấu hình khai báo 1 chỗ thành:
 * - JSON Schema strict cho AI Analyzer (`buildSchema()`),
 * - Khối chỉ dẫn `<dna_field_guide>` gửi kèm prompt (`buildFieldGuide()`),
 * - Skeleton DNA rỗng chuẩn (`emptyDna()`),
 * - Hydrator tương thích ngược cho hồ sơ DB cũ + gộp `overrides_json` (`hydrate()`),
 * - Bộ kiểm tra hợp lệ theo blueprint (`validate()`),
 * - Metadata sạch cho Frontend qua `GET /options` (`forUi()`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `config('writingstyle.dna_blueprint')` và dữ liệu `dna_json`/`overrides_json`.
 * - OUTPUT: schema, field guide, normalized DNA, errors list.
 * =====================================================================
 */
class DnaBlueprintService
{
    public const STATE_OBSERVED = 'observed';
    public const STATE_INFERRED = 'inferred';
    public const STATE_UNKNOWN = 'unknown';

    public const SCOPE_SINGLE = 'single_sample';
    public const SCOPE_CROSS = 'cross_sample';

    /** @var array<string, mixed>|null */
    private ?array $cachedBlueprint = null;

    /**
     * CHỨC NĂNG: Nạp cấu hình blueprint chuẩn (ưu tiên config Laravel, fallback file PHP).
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    public function blueprint(): array
    {
        if ($this->cachedBlueprint !== null) {
            return $this->cachedBlueprint;
        }

        $bp = config('writingstyle.dna_blueprint');
        if (! is_array($bp) || empty($bp['sections'])) {
            $path = __DIR__ . '/../../config/dna_blueprint.php';
            $bp = is_file($path) ? require $path : [];
        }

        return $this->cachedBlueprint = is_array($bp) ? $bp : [];
    }

    /**
     * CHỨC NĂNG: Phiên bản schema DNA hiện hành trong blueprint.
     * INPUT: không. OUTPUT: int. SIDE EFFECT: không.
     */
    public function schemaVersion(): int
    {
        return max(1, (int) ($this->blueprint()['schema_version'] ?? 1));
    }

    /**
     * CHỨC NĂNG: Mã băm ngắn định danh phiên bản cấu trúc blueprint hiện tại.
     * INPUT: không. OUTPUT: string (12 ký tự hex). SIDE EFFECT: không.
     */
    public function blueprintHash(): string
    {
        return substr(sha1((string) json_encode($this->enabledSpec())), 0, 12);
    }

    /**
     * CHỨC NĂNG: Danh sách 7 nhóm DNA kèm toàn bộ field đang bật (`enabled = true`).
     * INPUT: không. OUTPUT: array<string, array<string, mixed>>. SIDE EFFECT: không.
     */
    public function sections(): array
    {
        $raw = (array) ($this->blueprint()['sections'] ?? []);
        $result = [];

        foreach ($raw as $sectionKey => $section) {
            if (! is_array($section)) {
                continue;
            }
            $fields = $this->filterEnabledFields((array) ($section['fields'] ?? []));
            if ($fields === []) {
                continue;
            }
            $section['fields'] = $fields;
            $result[(string) $sectionKey] = $section;
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Danh sách extra fields đang bật (`enabled = true`).
     * INPUT: không. OUTPUT: array<string, array<string, mixed>>. SIDE EFFECT: không.
     */
    public function extraFields(): array
    {
        return $this->filterEnabledFields((array) ($this->blueprint()['extra_fields'] ?? []));
    }

    /**
     * CHỨC NĂNG: Xuất metadata blueprint gọn cho UI & endpoint `/options`.
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    public function forUi(): array
    {
        $bp = $this->blueprint();

        return [
            'schema_version' => $this->schemaVersion(),
            'blueprint_hash' => $this->blueprintHash(),
            'states'         => (array) ($bp['states'] ?? []),
            'scopes'         => (array) ($bp['scopes'] ?? []),
            'sections'       => $this->sections(),
            'extra_fields'   => $this->extraFields(),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh JSON Schema strict tự động từ `dna_blueprint.php`
     * (tương thích `DynamicJsonSchemaBuilder` của AiAgentStudio).
     * =====================================================================
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    public function buildSchema(): array
    {
        $rootProps = [];

        foreach ($this->sections() as $sectionKey => $section) {
            $sectionProps = [];
            foreach ($section['fields'] as $fieldKey => $spec) {
                $sectionProps[$fieldKey] = $this->buildFieldSchema($spec);
            }
            $rootProps[$sectionKey] = $this->buildObjectSchema($sectionProps);
        }

        foreach ($this->extraFields() as $fieldKey => $spec) {
            $rootProps[$fieldKey] = $this->buildFieldSchema($spec);
        }

        return $this->buildObjectSchema($rootProps);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh block chỉ dẫn `<dna_field_guide>` từ tất cả các field
     * đang bật để nhúng trực tiếp vào prompt cho Agent Giải mã.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function buildFieldGuide(): string
    {
        $lines = ["<dna_field_guide schema_version=\"{$this->schemaVersion()}\">"];

        foreach ($this->sections() as $sectionKey => $section) {
            $label = (string) ($section['label'] ?? $sectionKey);
            $lines[] = "## [{$sectionKey}] {$label}";

            foreach ($section['fields'] as $fieldKey => $spec) {
                $lines[] = $this->formatFieldGuideLine("{$sectionKey}.{$fieldKey}", $spec);
            }
        }

        $extraFields = $this->extraFields();
        if ($extraFields !== []) {
            $lines[] = '## [extra_fields] Trường bổ sung & bằng chứng';
            foreach ($extraFields as $fieldKey => $spec) {
                $lines[] = $this->formatFieldGuideLine($fieldKey, $spec);
            }
        }

        $lines[] = '</dna_field_guide>';

        return implode("\n", $lines);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Sinh khung DNA rỗng chuẩn theo blueprint hiện hành.
     * =====================================================================
     * INPUT: không. OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    public function emptyDna(): array
    {
        $dna = ['schema_version' => $this->schemaVersion()];

        foreach ($this->sections() as $sectionKey => $section) {
            $group = [];
            foreach ($section['fields'] as $fieldKey => $spec) {
                $group[$fieldKey] = $this->defaultFieldValue($spec);
            }
            $dna[$sectionKey] = $group;
        }

        foreach ($this->extraFields() as $fieldKey => $spec) {
            $dna[$fieldKey] = $this->defaultFieldValue($spec);
        }

        return $dna;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa & hydrate dữ liệu DNA (tương thích ngược bản cũ
     * khi thêm/bớt field và áp dụng `overrides_json` thủ công nếu có).
     * =====================================================================
     * INPUT: array $dna, array $overrides.
     * OUTPUT: array<string, mixed>. SIDE EFFECT: không.
     */
    public function hydrate(array $dna, array $overrides = []): array
    {
        $base = $this->emptyDna();

        foreach ($this->sections() as $sectionKey => $section) {
            $rawSection = is_array($dna[$sectionKey] ?? null) ? $dna[$sectionKey] : [];
            $overrideSection = is_array($overrides[$sectionKey] ?? null) ? $overrides[$sectionKey] : [];

            foreach ($section['fields'] as $fieldKey => $spec) {
                $candidate = array_key_exists($fieldKey, $overrideSection)
                    ? $overrideSection[$fieldKey]
                    : ($rawSection[$fieldKey] ?? $base[$sectionKey][$fieldKey]);

                $base[$sectionKey][$fieldKey] = $this->normalizeFieldValue($candidate, $spec);
            }
        }

        foreach ($this->extraFields() as $fieldKey => $spec) {
            $candidate = array_key_exists($fieldKey, $overrides)
                ? $overrides[$fieldKey]
                : ($dna[$fieldKey] ?? $base[$fieldKey]);

            $base[$fieldKey] = $this->normalizeFieldValue($candidate, $spec);
        }

        $base['schema_version'] = (int) ($dna['schema_version'] ?? $this->schemaVersion());

        return $base;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Kiểm tra DNA đầu vào so với định nghĩa trong `dna_blueprint.php`.
     * =====================================================================
     * INPUT: array<string, mixed> $dna.
     * OUTPUT: list<string> danh sách lỗi (rỗng = hợp lệ).
     * SIDE EFFECT: không.
     */
    public function validate(array $dna): array
    {
        $errors = [];

        foreach ($this->sections() as $sectionKey => $section) {
            $group = $dna[$sectionKey] ?? null;
            if (! is_array($group)) {
                $errors[] = "{$sectionKey}: thiếu nhóm DNA bắt buộc.";

                continue;
            }

            foreach ($section['fields'] as $fieldKey => $spec) {
                $this->validateField("{$sectionKey}.{$fieldKey}", $group[$fieldKey] ?? null, $spec, $errors);
            }
        }

        foreach ($this->extraFields() as $fieldKey => $spec) {
            if (array_key_exists($fieldKey, $dna)) {
                $this->validateField($fieldKey, $dna[$fieldKey], $spec, $errors);
            }
        }

        return $errors;
    }

    /**
     * CHỨC NĂNG: Trích giá trị hiển thị thuần từ 1 field (bóc vỏ supports_state).
     * INPUT: mixed $rawValue, array<string, mixed> $spec.
     * OUTPUT: mixed. SIDE EFFECT: không.
     */
    public function unwrapValue(mixed $rawValue, array $spec): mixed
    {
        if (! empty($spec['supports_state']) && is_array($rawValue) && array_key_exists('value', $rawValue)) {
            return $rawValue['value'];
        }

        return $rawValue;
    }

    /**
     * CHỨC NĂNG: Lấy trạng thái `observed | inferred | unknown` của 1 field.
     * INPUT: mixed $rawValue, array<string, mixed> $spec.
     * OUTPUT: string. SIDE EFFECT: không.
     */
    public function fieldState(mixed $rawValue, array $spec): string
    {
        if (empty($spec['supports_state'])) {
            return self::STATE_OBSERVED;
        }

        if (is_array($rawValue) && is_string($rawValue['state'] ?? null)) {
            $state = $rawValue['state'];
            if (in_array($state, [self::STATE_OBSERVED, self::STATE_INFERRED, self::STATE_UNKNOWN], true)) {
                return $state;
            }
        }

        return self::STATE_UNKNOWN;
    }

    /* =====================================================================
     * HELPER NỘI BỘ
     * ===================================================================== */

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, array<string, mixed>>
     */
    private function filterEnabledFields(array $fields): array
    {
        $enabled = [];
        foreach ($fields as $key => $spec) {
            if (! is_string($key) || ! is_array($spec)) {
                continue;
            }
            if (($spec['enabled'] ?? true) !== true) {
                continue;
            }
            $enabled[$key] = $spec;
        }

        return $enabled;
    }

    /** @return array<string, mixed> */
    private function enabledSpec(): array
    {
        return [
            'schema_version' => $this->schemaVersion(),
            'sections'       => $this->sections(),
            'extra_fields'   => $this->extraFields(),
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function buildFieldSchema(array $spec): array
    {
        $valueSchema = $this->buildValueSchema($spec);
        $description = trim((string) ($spec['ai_instruction'] ?? $spec['label'] ?? ''));

        if (empty($spec['supports_state'])) {
            if ($description !== '' && empty($valueSchema['description'])) {
                $valueSchema['description'] = $description;
            }

            return $valueSchema;
        }

        return $this->buildObjectSchema([
            'value'        => $valueSchema,
            'state'        => [
                'type'        => 'string',
                'enum'        => [self::STATE_OBSERVED, self::STATE_INFERRED, self::STATE_UNKNOWN],
                'description' => 'Mức độ chắc chắn: observed (thấy rõ), inferred (suy luận mềm), unknown (chưa đủ dữ liệu).',
            ],
            'scope'        => [
                'type'        => 'string',
                'enum'        => [self::SCOPE_SINGLE, self::SCOPE_CROSS],
                'description' => 'Phạm vi quan sát: single_sample hoặc cross_sample.',
            ],
            'evidence_ids' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'maxItems'    => 5,
                'description' => 'Mã trích dẫn từ mảng evidence (vd ["ev_01"]). Để [] nếu state=unknown.',
            ],
        ], $description);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function buildValueSchema(array $spec): array
    {
        $type = strtolower((string) ($spec['type'] ?? 'text'));
        $description = trim((string) ($spec['ai_instruction'] ?? ''));

        return match ($type) {
            'text', 'textarea', 'string' => array_filter([
                'type'        => 'string',
                'maxLength'   => isset($spec['max_length']) ? (int) $spec['max_length'] : null,
                'description' => $description !== '' ? $description : null,
            ], static fn ($v): bool => $v !== null),

            'enum' => $this->buildEnumValueSchema($spec, $description),

            'multi_enum' => array_filter([
                'type'        => 'array',
                'items'       => [
                    'type' => 'string',
                    'enum' => array_values((array) ($spec['options'] ?? [])),
                ],
                'maxItems'    => isset($spec['max_items']) ? (int) $spec['max_items'] : 6,
                'description' => $description !== '' ? $description : null,
            ], static fn ($v): bool => $v !== null),

            'tags' => array_filter([
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'maxItems'    => isset($spec['max_items']) ? (int) $spec['max_items'] : 10,
                'description' => $description !== '' ? $description : null,
            ], static fn ($v): bool => $v !== null),

            'bipolar_scale' => array_filter([
                'type'        => 'integer',
                'minimum'     => isset($spec['min']) ? (int) $spec['min'] : -2,
                'maximum'     => isset($spec['max']) ? (int) $spec['max'] : 2,
                'description' => $description !== '' ? $description : null,
            ], static fn ($v): bool => $v !== null),

            'number' => array_filter([
                'type'        => 'number',
                'minimum'     => $spec['minimum'] ?? null,
                'maximum'     => $spec['maximum'] ?? null,
                'description' => $description !== '' ? $description : null,
            ], static fn ($v): bool => $v !== null),

            'boolean' => array_filter([
                'type'        => 'boolean',
                'description' => $description !== '' ? $description : null,
            ], static fn ($v): bool => $v !== null),

            'object_list' => $this->buildObjectListSchema($spec, $description),

            default => throw new InvalidArgumentException("Loại field blueprint không hỗ trợ: {$type}"),
        };
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function buildEnumValueSchema(array $spec, string $description): array
    {
        $options = array_values((array) ($spec['options'] ?? []));
        if (! empty($spec['supports_state']) && ! in_array(self::STATE_UNKNOWN, $options, true)) {
            $options[] = self::STATE_UNKNOWN;
        }

        return array_filter([
            'type'        => 'string',
            'enum'        => $options,
            'description' => $description !== '' ? $description : null,
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    private function buildObjectListSchema(array $spec, string $description): array
    {
        $itemProps = [];
        foreach ((array) ($spec['item_fields'] ?? []) as $propKey => $propSpec) {
            if (! is_string($propKey) || ! is_array($propSpec)) {
                continue;
            }
            $propType = strtolower((string) ($propSpec['type'] ?? 'string'));
            $itemProps[$propKey] = array_filter([
                'type'        => in_array($propType, ['integer', 'number', 'boolean'], true) ? $propType : 'string',
                'description' => isset($propSpec['label']) ? (string) $propSpec['label'] : null,
            ], static fn ($v): bool => $v !== null);
        }

        return array_filter([
            'type'        => 'array',
            'items'       => $this->buildObjectSchema($itemProps),
            'maxItems'    => isset($spec['max_items']) ? (int) $spec['max_items'] : 8,
            'description' => $description !== '' ? $description : null,
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * @param  array<string, array<string, mixed>>  $properties
     * @return array<string, mixed>
     */
    private function buildObjectSchema(array $properties, string $description = ''): array
    {
        $schema = [
            'type'                 => 'object',
            'properties'           => $properties,
            'required'             => array_keys($properties),
            'additionalProperties' => false,
        ];

        if ($description !== '') {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /** @param array<string, mixed> $spec */
    private function formatFieldGuideLine(string $path, array $spec): string
    {
        $label = (string) ($spec['label'] ?? $path);
        $instruction = trim((string) ($spec['ai_instruction'] ?? ''));
        $type = (string) ($spec['type'] ?? 'text');

        $extras = [];
        if (in_array($type, ['enum', 'multi_enum'], true) && ! empty($spec['options'])) {
            $extras[] = 'options=[' . implode('|', (array) $spec['options']) . ']';
        }
        if ($type === 'bipolar_scale') {
            $min = (int) ($spec['min'] ?? -2);
            $max = (int) ($spec['max'] ?? 2);
            $left = (string) ($spec['left_label'] ?? '');
            $right = (string) ($spec['right_label'] ?? '');
            $extras[] = "scale={$min}({$left})..{$max}({$right})";
        }
        if (! empty($spec['supports_state'])) {
            $extras[] = 'supports_state=true';
        }

        $suffix = $extras !== [] ? ' (' . implode('; ', $extras) . ')' : '';

        return "- `{$path}` ({$label}){$suffix}: {$instruction}";
    }

    /** @param array<string, mixed> $spec */
    private function defaultFieldValue(array $spec): mixed
    {
        $type = strtolower((string) ($spec['type'] ?? 'text'));

        $inner = match ($type) {
            'tags', 'multi_enum', 'object_list' => [],
            'bipolar_scale' => 0,
            'number'        => null,
            'boolean'       => false,
            'enum'          => ! empty($spec['supports_state']) ? self::STATE_UNKNOWN : '',
            default         => '',
        };

        if (empty($spec['supports_state'])) {
            return $inner;
        }

        return [
            'value'        => $inner,
            'state'        => self::STATE_UNKNOWN,
            'scope'        => self::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];
    }

    /** @param array<string, mixed> $spec */
    private function normalizeFieldValue(mixed $candidate, array $spec): mixed
    {
        if (empty($spec['supports_state'])) {
            return $this->normalizeRawInnerValue($candidate, $spec);
        }

        $default = $this->defaultFieldValue($spec);

        if (is_array($candidate) && array_key_exists('value', $candidate)) {
            $state = in_array($candidate['state'] ?? null, [self::STATE_OBSERVED, self::STATE_INFERRED, self::STATE_UNKNOWN], true)
                ? (string) $candidate['state']
                : self::STATE_INFERRED;
            $scope = in_array($candidate['scope'] ?? null, [self::SCOPE_SINGLE, self::SCOPE_CROSS], true)
                ? (string) $candidate['scope']
                : self::SCOPE_SINGLE;
            $evidenceIds = is_array($candidate['evidence_ids'] ?? null)
                ? array_values(array_unique(array_filter(array_map(static fn ($id): string => trim((string) $id), $candidate['evidence_ids']))))
                : [];

            return [
                'value'        => $this->normalizeRawInnerValue($candidate['value'], $spec),
                'state'        => $state,
                'scope'        => $scope,
                'evidence_ids' => array_slice($evidenceIds, 0, 5),
            ];
        }

        // Hỗ trợ trường hợp dữ liệu cũ lưu thẳng giá trị không bọc supports_state.
        $normalizedInner = $this->normalizeRawInnerValue($candidate, $spec);
        $hasValue = is_array($normalizedInner)
            ? $normalizedInner !== []
            : ($normalizedInner !== '' && $normalizedInner !== null && $normalizedInner !== self::STATE_UNKNOWN);

        return [
            'value'        => $normalizedInner,
            'state'        => $hasValue ? self::STATE_INFERRED : $default['state'],
            'scope'        => self::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];
    }

    /** @param array<string, mixed> $spec */
    private function normalizeRawInnerValue(mixed $value, array $spec): mixed
    {
        $type = strtolower((string) ($spec['type'] ?? 'text'));

        return match ($type) {
            'tags' => is_array($value)
                ? array_values(array_unique(array_filter(array_map(
                    static fn ($item): string => trim((string) $item),
                    $value
                ), static fn (string $s): bool => $s !== '')))
                : [],

            'multi_enum' => is_array($value)
                ? array_values(array_intersect(
                    array_map('strval', $value),
                    (array) ($spec['options'] ?? [])
                ))
                : [],

            'bipolar_scale' => is_numeric($value)
                ? max((int) ($spec['min'] ?? -2), min((int) ($spec['max'] ?? 2), (int) round((float) $value)))
                : 0,

            'number' => is_numeric($value) ? (float) $value : null,

            'boolean' => (bool) $value,

            'enum' => is_string($value) ? trim($value) : '',

            'object_list' => $this->normalizeObjectList($value, $spec),

            default => is_scalar($value) ? trim((string) $value) : '',
        };
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return list<array<string, mixed>>
     */
    private function normalizeObjectList(mixed $value, array $spec): array
    {
        if (! is_array($value)) {
            return [];
        }

        $itemFields = (array) ($spec['item_fields'] ?? []);
        $maxItems = isset($spec['max_items']) ? (int) $spec['max_items'] : 16;
        $out = [];

        foreach ($value as $row) {
            if (! is_array($row)) {
                continue;
            }
            $cleanRow = [];
            foreach ($itemFields as $key => $itemSpec) {
                if (! is_string($key) || ! is_array($itemSpec)) {
                    continue;
                }
                $propType = strtolower((string) ($itemSpec['type'] ?? 'string'));
                $cell = $row[$key] ?? null;
                $cleanRow[$key] = match ($propType) {
                    'integer' => is_numeric($cell) ? (int) $cell : 0,
                    'number'  => is_numeric($cell) ? (float) $cell : 0.0,
                    'boolean' => (bool) $cell,
                    default   => is_scalar($cell) ? trim((string) $cell) : '',
                };
            }
            if ($cleanRow !== []) {
                $out[] = $cleanRow;
            }
            if (count($out) >= $maxItems) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $spec
     * @param  list<string>  $errors
     */
    private function validateField(string $path, mixed $raw, array $spec, array &$errors): void
    {
        $value = $raw;
        if (! empty($spec['supports_state'])) {
            if (! is_array($raw) || ! array_key_exists('value', $raw)) {
                $errors[] = "{$path}: thiếu cấu trúc {value, state, scope, evidence_ids}.";

                return;
            }

            $state = $raw['state'] ?? null;
            if (! in_array($state, [self::STATE_OBSERVED, self::STATE_INFERRED, self::STATE_UNKNOWN], true)) {
                $errors[] = "{$path}.state: giá trị '{$state}' không hợp lệ.";
            }

            $scope = $raw['scope'] ?? null;
            if (! in_array($scope, [self::SCOPE_SINGLE, self::SCOPE_CROSS], true)) {
                $errors[] = "{$path}.scope: giá trị '{$scope}' không hợp lệ.";
            }

            $value = $raw['value'];
        }

        $type = strtolower((string) ($spec['type'] ?? 'text'));
        if ($type === 'enum') {
            $allowed = (array) ($spec['options'] ?? []);
            if (! empty($spec['supports_state'])) {
                $allowed[] = self::STATE_UNKNOWN;
            }
            if ($value !== null && $value !== '' && (! is_string($value) || ! in_array($value, $allowed, true))) {
                $errors[] = "{$path}: '{$value}' không thuộc danh sách cho phép.";
            }
        } elseif ($type === 'multi_enum') {
            if (! is_array($value)) {
                $errors[] = "{$path}: phải là mảng lựa chọn.";

                return;
            }
            $allowed = (array) ($spec['options'] ?? []);
            foreach ($value as $item) {
                if (! is_string($item) || ! in_array($item, $allowed, true)) {
                    $errors[] = "{$path}: '{$item}' không thuộc danh sách cho phép.";
                }
            }
        } elseif ($type === 'bipolar_scale') {
            $min = (int) ($spec['min'] ?? -2);
            $max = (int) ($spec['max'] ?? 2);
            if (! is_numeric($value) || $value < $min || $value > $max) {
                $errors[] = "{$path}: giá trị phải nằm trong [{$min}, {$max}].";
            }
        } elseif ($type === 'number' && $value !== null) {
            if (! is_numeric($value)) {
                $errors[] = "{$path}: phải là giá trị số.";
            } else {
                if (isset($spec['minimum']) && $value < $spec['minimum']) {
                    $errors[] = "{$path}: nhỏ hơn ngưỡng tối thiểu {$spec['minimum']}.";
                }
                if (isset($spec['maximum']) && $value > $spec['maximum']) {
                    $errors[] = "{$path}: vượt quá ngưỡng tối đa {$spec['maximum']}.";
                }
            }
        }
    }
}
