<?php

namespace Modules\WritingStyle\Services\Dna;

use Modules\WritingStyle\Services\DnaBlueprintService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tạo khung DNA rỗng, chuẩn hóa/hydrate và validate DNA.
 * =====================================================================
 * Chịu trách nhiệm toàn bộ thao tác dữ liệu DNA ở tầng DB & API:
 * - Sinh skeleton DNA mặc định khớp cấu trúc blueprint hiện hành,
 * - Hydrate dữ liệu thô + áp dụng `overrides_json` thủ công,
 * - Kiểm tra hợp lệ từng section/field theo spec (enum, scale, range, state/scope),
 * - Trích xuất giá trị thuần (`unwrapValue`) và trạng thái (`fieldState`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - emptyDna()               : Sinh khung DNA mặc định theo sections & extraFields.
 * - hydrate()                : Chuẩn hóa dữ liệu DNA + trộn `overrides_json` + bọc state.
 * - validate()               : Kiểm tra toàn bộ sections & extraFields, trả danh sách lỗi.
 * - unwrapValue()            : Bóc lớp bọc supports_state lấy giá trị thuần.
 * - fieldState()             : Đọc trạng thái observed | inferred | unknown của 1 field.
 * - defaultFieldValue()      : Sinh giá trị mặc định cho 1 field theo type & supports_state.
 * - normalizeFieldValue()    : Chuẩn hóa giá trị 1 field (cả dạng bọc state lẫn giá trị thô).
 * - normalizeRawInnerValue() : Ép kiểu/làm sạch phần value bên trong theo type.
 * - normalizeObjectList()    : Chuẩn hóa mảng đối tượng cho field kiểu object_list.
 * - validateField()          : Kiểm tra 1 field đơn lẻ và ghi lỗi vào mảng tham chiếu $errors.
 * =====================================================================
 */
class DnaValidatorHydrator
{
    /**
     * CHỨC NĂNG: Sinh khung DNA rỗng chuẩn theo phiên bản và danh sách sections/extraFields.
     * INPUT: int $schemaVersion, array<string, array<string, mixed>> $sections, array<string, array<string, mixed>> $extraFields.
     * OUTPUT: array<string, mixed>.
     */
    public function emptyDna(int $schemaVersion, array $sections, array $extraFields): array
    {
        $dna = ['schema_version' => $schemaVersion];

        foreach ($sections as $sectionKey => $section) {
            $group = [];
            foreach ((array) ($section['fields'] ?? []) as $fieldKey => $spec) {
                $group[$fieldKey] = $this->defaultFieldValue($spec);
            }
            $dna[$sectionKey] = $group;
        }

        foreach ($extraFields as $fieldKey => $spec) {
            $dna[$fieldKey] = $this->defaultFieldValue($spec);
        }

        return $dna;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa & hydrate dữ liệu DNA kết hợp `overrides_json` thủ công (nếu có).
     * INPUT: array $dna, array $overrides, int $schemaVersion, array $sections, array $extraFields.
     * OUTPUT: array<string, mixed>.
     */
    public function hydrate(
        array $dna,
        array $overrides,
        int $schemaVersion,
        array $sections,
        array $extraFields,
    ): array {
        $base = $this->emptyDna($schemaVersion, $sections, $extraFields);

        foreach ($sections as $sectionKey => $section) {
            $rawSection = is_array($dna[$sectionKey] ?? null) ? $dna[$sectionKey] : [];
            $overrideSection = is_array($overrides[$sectionKey] ?? null) ? $overrides[$sectionKey] : [];

            foreach ((array) ($section['fields'] ?? []) as $fieldKey => $spec) {
                $candidate = array_key_exists($fieldKey, $overrideSection)
                    ? $overrideSection[$fieldKey]
                    : ($rawSection[$fieldKey] ?? $base[$sectionKey][$fieldKey]);

                $base[$sectionKey][$fieldKey] = $this->normalizeFieldValue($candidate, $spec);
            }
        }

        foreach ($extraFields as $fieldKey => $spec) {
            $candidate = array_key_exists($fieldKey, $overrides)
                ? $overrides[$fieldKey]
                : ($dna[$fieldKey] ?? $base[$fieldKey]);

            $base[$fieldKey] = $this->normalizeFieldValue($candidate, $spec);
        }

        $base['schema_version'] = (int) ($dna['schema_version'] ?? $schemaVersion);

        return $base;
    }

    /**
     * CHỨC NĂNG: Kiểm tra DNA đầu vào so với định nghĩa sections & extraFields của blueprint.
     * INPUT: array<string, mixed> $dna, array $sections, array $extraFields.
     * OUTPUT: list<string> danh sách thông báo lỗi (mảng rỗng = hợp lệ).
     */
    public function validate(array $dna, array $sections, array $extraFields): array
    {
        $errors = [];

        foreach ($sections as $sectionKey => $section) {
            $group = $dna[$sectionKey] ?? null;
            if (! is_array($group)) {
                $errors[] = "{$sectionKey}: thiếu nhóm DNA bắt buộc.";

                continue;
            }

            foreach ((array) ($section['fields'] ?? []) as $fieldKey => $spec) {
                $this->validateField("{$sectionKey}.{$fieldKey}", $group[$fieldKey] ?? null, $spec, $errors);
            }
        }

        foreach ($extraFields as $fieldKey => $spec) {
            if (array_key_exists($fieldKey, $dna)) {
                $this->validateField($fieldKey, $dna[$fieldKey], $spec, $errors);
            }
        }

        return $errors;
    }

    /**
     * CHỨC NĂNG: Trích giá trị hiển thị thuần từ 1 field (bóc vỏ supports_state nếu có).
     * INPUT: mixed $rawValue, array<string, mixed> $spec. OUTPUT: mixed.
     */
    public function unwrapValue(mixed $rawValue, array $spec): mixed
    {
        if (! empty($spec['supports_state']) && is_array($rawValue) && array_key_exists('value', $rawValue)) {
            return $rawValue['value'];
        }

        return $rawValue;
    }

    /**
     * CHỨC NĂNG: Lấy trạng thái `observed | inferred | unknown` của 1 field DNA.
     * INPUT: mixed $rawValue, array<string, mixed> $spec. OUTPUT: string.
     */
    public function fieldState(mixed $rawValue, array $spec): string
    {
        if (empty($spec['supports_state'])) {
            return DnaBlueprintService::STATE_OBSERVED;
        }

        if (is_array($rawValue) && is_string($rawValue['state'] ?? null)) {
            $state = $rawValue['state'];
            if (in_array($state, [
                DnaBlueprintService::STATE_OBSERVED,
                DnaBlueprintService::STATE_INFERRED,
                DnaBlueprintService::STATE_UNKNOWN,
            ], true)) {
                return $state;
            }
        }

        return DnaBlueprintService::STATE_UNKNOWN;
    }

    /**
     * CHỨC NĂNG: Sinh giá trị mặc định cho 1 field theo type và cờ supports_state.
     * INPUT: array<string, mixed> $spec. OUTPUT: mixed.
     */
    private function defaultFieldValue(array $spec): mixed
    {
        $type = strtolower((string) ($spec['type'] ?? 'text'));

        $inner = match ($type) {
            'tags', 'multi_enum', 'object_list' => [],
            'bipolar_scale' => 0,
            'number'        => null,
            'boolean'       => false,
            'enum'          => ! empty($spec['supports_state']) ? DnaBlueprintService::STATE_UNKNOWN : '',
            default         => '',
        };

        if (empty($spec['supports_state'])) {
            return $inner;
        }

        return [
            'value'        => $inner,
            'state'        => DnaBlueprintService::STATE_UNKNOWN,
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa giá trị 1 field (tự bọc state/scope/evidence_ids nếu đầu vào ở dạng thô).
     * INPUT: mixed $candidate, array<string, mixed> $spec. OUTPUT: mixed.
     */
    private function normalizeFieldValue(mixed $candidate, array $spec): mixed
    {
        if (empty($spec['supports_state'])) {
            return $this->normalizeRawInnerValue($candidate, $spec);
        }

        $default = $this->defaultFieldValue($spec);

        if (is_array($candidate) && array_key_exists('value', $candidate)) {
            $state = in_array($candidate['state'] ?? null, [
                DnaBlueprintService::STATE_OBSERVED,
                DnaBlueprintService::STATE_INFERRED,
                DnaBlueprintService::STATE_UNKNOWN,
            ], true)
                ? (string) $candidate['state']
                : DnaBlueprintService::STATE_INFERRED;

            $scope = in_array($candidate['scope'] ?? null, [
                DnaBlueprintService::SCOPE_SINGLE,
                DnaBlueprintService::SCOPE_CROSS,
            ], true)
                ? (string) $candidate['scope']
                : DnaBlueprintService::SCOPE_SINGLE;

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

        // Hỗ trợ trường hợp đầu vào/dữ liệu cũ lưu thẳng giá trị không bọc supports_state.
        $normalizedInner = $this->normalizeRawInnerValue($candidate, $spec);
        $hasValue = is_array($normalizedInner)
            ? $normalizedInner !== []
            : ($normalizedInner !== '' && $normalizedInner !== null && $normalizedInner !== DnaBlueprintService::STATE_UNKNOWN);

        return [
            'value'        => $normalizedInner,
            'state'        => $hasValue ? DnaBlueprintService::STATE_INFERRED : $default['state'],
            'scope'        => DnaBlueprintService::SCOPE_SINGLE,
            'evidence_ids' => [],
        ];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa kiểu dữ liệu của phần giá trị lõi theo spec.type.
     * INPUT: mixed $value, array<string, mixed> $spec. OUTPUT: mixed.
     */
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
     * CHỨC NĂNG: Chuẩn hóa mảng đối tượng cho field kiểu `object_list` và giới hạn theo max_items.
     * INPUT: mixed $value, array<string, mixed> $spec. OUTPUT: list<array<string, mixed>>.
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
     * CHỨC NĂNG: Kiểm tra 1 field theo luật supports_state, enum, multi_enum, bipolar_scale, number.
     * INPUT: string $path, mixed $raw, array<string, mixed> $spec, list<string> &$errors.
     * OUTPUT: void (đẩy lỗi vào $errors).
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
            if (! in_array($state, [
                DnaBlueprintService::STATE_OBSERVED,
                DnaBlueprintService::STATE_INFERRED,
                DnaBlueprintService::STATE_UNKNOWN,
            ], true)) {
                $errors[] = "{$path}.state: giá trị '{$state}' không hợp lệ.";
            }

            $scope = $raw['scope'] ?? null;
            if (! in_array($scope, [
                DnaBlueprintService::SCOPE_SINGLE,
                DnaBlueprintService::SCOPE_CROSS,
            ], true)) {
                $errors[] = "{$path}.scope: giá trị '{$scope}' không hợp lệ.";
            }

            $value = $raw['value'];
        }

        $type = strtolower((string) ($spec['type'] ?? 'text'));
        if ($type === 'enum') {
            $allowed = (array) ($spec['options'] ?? []);
            if (! empty($spec['supports_state'])) {
                $allowed[] = DnaBlueprintService::STATE_UNKNOWN;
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
