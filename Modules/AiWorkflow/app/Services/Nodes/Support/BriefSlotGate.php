<?php

namespace Modules\AiWorkflow\Services\Nodes\Support;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cổng kiểm định & hợp nhất thông số thuần PHP (`BriefSlotGate`)
 * cho `CollectBriefNodeExecutor` (`0 token`, lọc giá trị ảo giác & ép kiểu).
 * =====================================================================
 */
class BriefSlotGate
{
    private const JUNK_PLACEHOLDERS = [
        'null',
        'undefined',
        'n/a',
        'na',
        'none',
        'unknown',
        'chưa rõ',
        'chua ro',
        'chưa biết',
        'chua biet',
        'chưa có',
        'chua co',
        '?',
    ];

    /**
     * Chuẩn hóa danh sách cấu hình `slots` của node `collect_brief`.
     *
     * @return array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>
     */
    public function normalizeSlotSpecs(mixed $rawSlots): array
    {
        if (! is_array($rawSlots)) {
            return [];
        }

        $specs = [];
        foreach ($rawSlots as $slot) {
            if (! is_array($slot)) {
                continue;
            }
            $key = trim((string) ($slot['key'] ?? ''));
            if ($key === '') {
                continue;
            }

            $enum = is_array($slot['enum'] ?? null)
                ? array_values(array_filter(array_map('strval', $slot['enum']), static fn (string $v): bool => trim($v) !== ''))
                : [];

            $specs[$key] = [
                'key'      => $key,
                'label'    => trim((string) ($slot['label'] ?? $key)),
                'type'     => strtolower(trim((string) ($slot['type'] ?? 'string'))),
                'required' => array_key_exists('required', $slot) ? (bool) $slot['required'] : true,
                'hint'     => trim((string) ($slot['hint'] ?? '')),
                'enum'     => $enum,
            ];
        }

        return $specs;
    }

    /**
     * Hợp nhất các slot do LLM bóc tách vào `currentSlots` (bỏ qua giá trị rỗng / rác / sai kiểu).
     *
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  array<string, mixed>  $currentSlots
     * @param  array<string, mixed>  $extracted
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     */
    public function mergeExtractedSlots(array $slotSpecs, array $currentSlots, array $extracted): array
    {
        $merged = $currentSlots;
        $applied = [];

        foreach ($slotSpecs as $key => $spec) {
            if (! array_key_exists($key, $extracted)) {
                continue;
            }

            $coerced = $this->sanitizeAndCoerceSlotValue($extracted[$key], $spec['type'], $spec['enum']);
            if ($coerced !== null) {
                $merged[$key] = $coerced;
                $applied[$key] = $coerced;
            }
        }

        return [$merged, $applied];
    }

    /**
     * Tính danh sách khóa `required` vẫn đang thiếu sau khi hợp nhất.
     *
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  array<string, mixed>  $slots
     * @return list<string>
     */
    public function computeMissingRequiredKeys(array $slotSpecs, array $slots): array
    {
        $missing = [];
        foreach ($slotSpecs as $key => $spec) {
            if (! $spec['required']) {
                continue;
            }

            if (! array_key_exists($key, $slots) || $slots[$key] === null) {
                $missing[] = $key;
                continue;
            }

            if (is_string($slots[$key]) && trim($slots[$key]) === '') {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * Sinh câu hỏi dự phòng khi LLM trả `reply_text` rỗng nhưng vẫn còn thiếu slot bắt buộc.
     *
     * @param  array<string, array{key: string, label: string, type: string, required: bool, hint: string, enum: list<string>}>  $slotSpecs
     * @param  list<string>  $missingKeys
     */
    public function buildFallbackQuestion(array $slotSpecs, array $missingKeys, int $maxQuestions): string
    {
        $picked = array_slice($missingKeys, 0, $maxQuestions);
        $labels = array_map(static fn (string $k): string => mb_strtolower($slotSpecs[$k]['label'] ?? $k), $picked);

        return 'Dạ anh/chị cho em xin thêm thông tin ' . implode(' và ', $labels) . ' để em tư vấn chuẩn nhất cho mình ạ?';
    }

    /**
     * @param  list<string>  $enum
     */
    private function sanitizeAndCoerceSlotValue(mixed $raw, string $type, array $enum): mixed
    {
        if ($raw === null || is_array($raw) || is_object($raw)) {
            return null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || in_array(mb_strtolower($trimmed), self::JUNK_PLACEHOLDERS, true)) {
                return null;
            }
            $raw = $trimmed;
        }

        $value = match ($type) {
            'integer', 'int' => is_numeric($raw) ? (int) $raw : null,
            'number', 'float' => is_numeric($raw) ? (float) $raw : null,
            'boolean', 'bool' => is_bool($raw) ? $raw : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            default => (string) $raw,
        };

        if ($value === null) {
            return null;
        }

        if ($enum !== [] && is_string($value) && ! in_array($value, $enum, true)) {
            return null;
        }

        return $value;
    }
}
