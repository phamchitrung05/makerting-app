<?php

namespace Modules\WritingStyle\Services\Dna;

use InvalidArgumentException;
use Modules\WritingStyle\Services\DnaBlueprintService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Biên dịch Blueprint DNA thành JSON Schema & Field Guide AI.
 * =====================================================================
 * Chịu trách nhiệm duy nhất chuyển tập sections + extraFields đã bật từ
 * blueprint thành:
 * - JSON Schema strict (tương thích DynamicJsonSchemaBuilder / Structured Output),
 * - Khối hướng dẫn `<dna_field_guide>` nhúng trực tiếp vào prompt cho Agent.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - buildSchema()          : Sinh JSON Schema strict gốc cho toàn bộ sections & extraFields.
 * - buildFieldGuide()      : Sinh chuỗi `<dna_field_guide>` liệt kê mọi field & ràng buộc.
 * - buildFieldSchema()     : Dựng schema cho 1 field (có/không bọc supports_state).
 * - buildValueSchema()     : Ánh xạ từng kiểu field (text/enum/multi_enum/tags/bipolar_scale/number/boolean/object_list).
 * - buildEnumValueSchema() : Sinh enum schema (tự thêm 'unknown' khi supports_state = true).
 * - buildObjectListSchema(): Sinh schema mảng object cho field kiểu object_list.
 * - buildObjectSchema()    : Dựng object schema strict (required toàn bộ + additionalProperties=false).
 * - formatFieldGuideLine() : Định dạng 1 dòng hướng dẫn field trong `<dna_field_guide>`.
 * =====================================================================
 */
class DnaSchemaBuilder
{
    /**
     * CHỨC NĂNG: Sinh JSON Schema strict từ danh sách sections & extraFields đang bật.
     * INPUT: array<string, array<string, mixed>> $sections, array<string, array<string, mixed>> $extraFields.
     * OUTPUT: array<string, mixed> JSON Schema strict.
     * EXCEPTION: InvalidArgumentException khi blueprint chứa kiểu field không hỗ trợ.
     */
    public function buildSchema(array $sections, array $extraFields): array
    {
        $rootProps = [];

        foreach ($sections as $sectionKey => $section) {
            $sectionProps = [];
            foreach ((array) ($section['fields'] ?? []) as $fieldKey => $spec) {
                $sectionProps[$fieldKey] = $this->buildFieldSchema($spec);
            }
            $rootProps[$sectionKey] = $this->buildObjectSchema($sectionProps);
        }

        foreach ($extraFields as $fieldKey => $spec) {
            $rootProps[$fieldKey] = $this->buildFieldSchema($spec);
        }

        return $this->buildObjectSchema($rootProps);
    }

    /**
     * CHỨC NĂNG: Sinh khối text `<dna_field_guide>` từ toàn bộ field đang bật để nhúng prompt.
     * INPUT: int $schemaVersion, array<string, array<string, mixed>> $sections, array<string, array<string, mixed>> $extraFields.
     * OUTPUT: string.
     */
    public function buildFieldGuide(int $schemaVersion, array $sections, array $extraFields): string
    {
        $lines = ["<dna_field_guide schema_version=\"{$schemaVersion}\">"];

        foreach ($sections as $sectionKey => $section) {
            $label = (string) ($section['label'] ?? $sectionKey);
            $lines[] = "## [{$sectionKey}] {$label}";

            foreach ((array) ($section['fields'] ?? []) as $fieldKey => $spec) {
                $lines[] = $this->formatFieldGuideLine("{$sectionKey}.{$fieldKey}", $spec);
            }
        }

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
     * CHỨC NĂNG: Dựng schema cho 1 field đơn lẻ (bọc {value, state, scope, evidence_ids} nếu supports_state).
     * INPUT: array<string, mixed> $spec. OUTPUT: array<string, mixed>.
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
                'enum'        => [
                    DnaBlueprintService::STATE_OBSERVED,
                    DnaBlueprintService::STATE_INFERRED,
                    DnaBlueprintService::STATE_UNKNOWN,
                ],
                'description' => 'Mức độ chắc chắn: observed (thấy rõ), inferred (suy luận mềm), unknown (chưa đủ dữ liệu).',
            ],
            'scope'        => [
                'type'        => 'string',
                'enum'        => [
                    DnaBlueprintService::SCOPE_SINGLE,
                    DnaBlueprintService::SCOPE_CROSS,
                ],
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
     * CHỨC NĂNG: Ánh xạ định nghĩa kiểu dữ liệu blueprint sang JSON Schema của phần value.
     * INPUT: array<string, mixed> $spec. OUTPUT: array<string, mixed>.
     * EXCEPTION: InvalidArgumentException khi gặp type chưa khai báo.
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
     * CHỨC NĂNG: Sinh JSON Schema cho field kiểu enum (tự bổ sung 'unknown' khi supports_state).
     * INPUT: array<string, mixed> $spec, string $description. OUTPUT: array<string, mixed>.
     */
    private function buildEnumValueSchema(array $spec, string $description): array
    {
        $options = array_values((array) ($spec['options'] ?? []));
        if (! empty($spec['supports_state']) && ! in_array(DnaBlueprintService::STATE_UNKNOWN, $options, true)) {
            $options[] = DnaBlueprintService::STATE_UNKNOWN;
        }

        return array_filter([
            'type'        => 'string',
            'enum'        => $options,
            'description' => $description !== '' ? $description : null,
        ], static fn ($v): bool => $v !== null);
    }

    /**
     * CHỨC NĂNG: Sinh JSON Schema cho field kiểu mảng đối tượng (`object_list`).
     * INPUT: array<string, mixed> $spec, string $description. OUTPUT: array<string, mixed>.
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
     * CHỨC NĂNG: Dựng object JSON Schema strict (bắt buộc tất cả key + chặn thuộc tính lạ).
     * INPUT: array<string, array<string, mixed>> $properties, string $description.
     * OUTPUT: array<string, mixed>.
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

    /**
     * CHỨC NĂNG: Định dạng một dòng chỉ dẫn cho 1 field trong block `<dna_field_guide>`.
     * INPUT: string $path, array<string, mixed> $spec. OUTPUT: string.
     */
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
}
