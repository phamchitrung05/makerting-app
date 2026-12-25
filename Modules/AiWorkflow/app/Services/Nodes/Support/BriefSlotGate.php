<?php

namespace Modules\AiWorkflow\Services\Nodes\Support;

use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cổng kiểm định & hợp nhất thông số thuần PHP (`BriefSlotGate`)
 * cho `CollectBriefNodeExecutor` (`0 token`, lọc giá trị rác, kiểm kiểu
 * `number`/`phone`/`enum` và bảo vệ yêu cầu xác nhận slot `inferred`).
 * =====================================================================
 */
class BriefSlotGate
{
    private const JUNK_PLACEHOLDERS = [
        'null', 'undefined', 'n/a', 'na', 'none', 'unknown',
        'chưa rõ', 'chua ro', 'chưa biết', 'chua biet', 'chưa có', 'chua co',
        'tùy', 'tuy', 'sao cũng được', 'sao cung duoc', 'để xem', 'de xem', '?',
    ];

    /** @var list<string> */
    private const EXPLICIT_OPT_OUT_PHRASES = [
        'đừng nhắn nữa', 'dung nhan nua',
        'khỏi nhắn nữa', 'khoi nhan nua',
        'không cần nhắn nữa', 'khong can nhan nua',
        'đừng làm phiền', 'dung lam phien',
        'ngừng nhắn', 'ngung nhan',
        'đừng nhắc nữa', 'dung nhac nua',
    ];

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách cấu hình `slots` của node `collect_brief`.
     *
     * @return array<string, array{
     *     key: string,
     *     label: string,
     *     type: string,
     *     required: bool,
     *     hint: string,
     *     enum: list<string>,
     *     min_value: ?float,
     *     max_value: ?float,
     *     require_explicit_confirm: bool,
     * }>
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

            $rawEnum = $slot['enum'] ?? ($slot['enum_options'] ?? []);
            if (is_string($rawEnum)) {
                $rawEnum = preg_split('/[,;\n]+/u', $rawEnum) ?: [];
            }
            $enum = is_array($rawEnum)
                ? array_values(array_filter(array_map(static fn (mixed $v): string => trim((string) $v), $rawEnum), static fn (string $v): bool => $v !== ''))
                : [];

            $minVal = isset($slot['min_value']) && $slot['min_value'] !== '' && is_numeric($slot['min_value'])
                ? (float) $slot['min_value']
                : null;
            $maxVal = isset($slot['max_value']) && $slot['max_value'] !== '' && is_numeric($slot['max_value'])
                ? (float) $slot['max_value']
                : null;

            $specs[$key] = [
                'key'                      => $key,
                'label'                    => trim((string) ($slot['label'] ?? $key)),
                'type'                     => strtolower(trim((string) ($slot['type'] ?? 'string'))),
                'required'                 => array_key_exists('required', $slot) ? (bool) $slot['required'] : true,
                'hint'                     => trim((string) ($slot['hint'] ?? '')),
                'enum'                     => $enum,
                'min_value'                => $minVal,
                'max_value'                => $maxVal,
                'require_explicit_confirm' => (bool) ($slot['require_explicit_confirm'] ?? false),
            ];
        }

        return $specs;
    }

    /**
     * CHỨC NĂNG: Hợp nhất các slot do LLM bóc tách vào `currentSlots` (lọc rác, ép kiểu chuẩn `0 token`).
     *
     * @param  array<string, array<string, mixed>>  $slotSpecs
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

            $coerced = $this->sanitizeAndCoerceSlotValue($extracted[$key], $spec);
            if ($coerced !== null) {
                $merged[$key] = $coerced;
                $applied[$key] = $coerced;
            }
        }

        return [$merged, $applied];
    }

    /**
     * CHỨC NĂNG: Tính danh sách khóa `required` vẫn đang thiếu (hoặc mới chỉ `inferred` nhưng bật `require_explicit_confirm`).
     *
     * @param  array<string, array<string, mixed>>  $slotSpecs
     * @param  array<string, mixed>  $slots
     * @param  array<string, mixed>  $slotsMeta
     * @return list<string>
     */
    public function computeMissingRequiredKeys(array $slotSpecs, array $slots, array $slotsMeta = []): array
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
                continue;
            }

            if (
                (bool) ($spec['require_explicit_confirm'] ?? false)
                && (($slotsMeta[$key]['status'] ?? null) === WorkflowRunStateManager::SLOT_STATUS_INFERRED)
            ) {
                $missing[] = $key;
            }
        }

        return $missing;
    }

    /**
     * CHỨC NĂNG: Trả về danh sách các slot hiện mới là `inferred` và đang cần khách xác nhận lại.
     *
     * @param  array<string, array<string, mixed>>  $slotSpecs
     * @param  array<string, mixed>  $slots
     * @param  array<string, mixed>  $slotsMeta
     * @return list<string>
     */
    public function computeUnconfirmedInferredKeys(array $slotSpecs, array $slots, array $slotsMeta): array
    {
        $unconfirmed = [];
        foreach ($slotSpecs as $key => $spec) {
            if (
                (bool) ($spec['require_explicit_confirm'] ?? false)
                && array_key_exists($key, $slots)
                && $slots[$key] !== null
                && (($slotsMeta[$key]['status'] ?? null) === WorkflowRunStateManager::SLOT_STATUS_INFERRED)
            ) {
                $unconfirmed[] = $key;
            }
        }

        return $unconfirmed;
    }

    /**
     * CHỨC NĂNG: Nhận diện `0 token` câu từ chối làm phiền rõ ràng (chốt bảo vệ cuối chống spam khách).
     */
    public function isExplicitOptOutPhrase(string $message): bool
    {
        $normalized = mb_strtolower(trim($message), 'UTF-8');
        if ($normalized === '') {
            return false;
        }

        foreach (self::EXPLICIT_OPT_OUT_PHRASES as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Sinh câu hỏi dự phòng khi LLM trả `reply_text` rỗng nhưng vẫn còn thiếu slot bắt buộc.
     *
     * @param  array<string, array<string, mixed>>  $slotSpecs
     * @param  list<string>  $missingKeys
     */
    public function buildFallbackQuestion(array $slotSpecs, array $missingKeys, int $maxQuestions): string
    {
        $picked = array_slice($missingKeys, 0, $maxQuestions);
        $labels = array_map(static fn (string $k): string => mb_strtolower((string) ($slotSpecs[$k]['label'] ?? $k)), $picked);

        return 'Dạ anh/chị cho em xin thêm thông tin ' . implode(' và ', $labels) . ' để em tư vấn chuẩn nhất cho mình ạ?';
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function sanitizeAndCoerceSlotValue(mixed $raw, array $spec): mixed
    {
        if ($raw === null || is_array($raw) || is_object($raw)) {
            return null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if ($trimmed === '' || in_array(mb_strtolower($trimmed, 'UTF-8'), self::JUNK_PLACEHOLDERS, true)) {
                return null;
            }
            $raw = $trimmed;
        }

        $type = (string) ($spec['type'] ?? 'string');
        $enum = is_array($spec['enum'] ?? null) ? $spec['enum'] : [];

        $value = match ($type) {
            'integer', 'int'  => $this->coerceNumeric($raw, integerOnly: true, min: $spec['min_value'] ?? null, max: $spec['max_value'] ?? null),
            'number', 'float' => $this->coerceNumeric($raw, integerOnly: false, min: $spec['min_value'] ?? null, max: $spec['max_value'] ?? null),
            'phone'           => $this->coercePhone($raw),
            'boolean', 'bool' => is_bool($raw) ? $raw : filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE),
            default           => (string) $raw,
        };

        if ($value === null) {
            return null;
        }

        if ($enum !== [] && is_string($value)) {
            $matched = $this->matchEnumValue($value, $enum);
            if ($matched === null) {
                return null;
            }

            return $matched;
        }

        return $value;
    }

    /**
     * CHỨC NĂNG: Ép số thuần PHP (hỗ trợ `1.000`, `1,000`, `1k`, `1.5k`, `2 ngàn`, `500 cái`) và kiểm tra khoảng `min`/`max`.
     */
    private function coerceNumeric(mixed $raw, bool $integerOnly, ?float $min, ?float $max): int|float|null
    {
        $numeric = null;

        if (is_int($raw) || is_float($raw)) {
            $numeric = (float) $raw;
        } elseif (is_string($raw)) {
            $clean = mb_strtolower(trim($raw), 'UTF-8');

            // Dạng viết tắt phổ biến tiếng Việt: "1k", "1.5k", "2 nghìn", "2 ngàn", "5 trăm"
            if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(k|nghìn|nghin|ngàn|ngan)\b/u', $clean, $m) === 1) {
                $numeric = (float) str_replace(',', '.', $m[1]) * 1000;
            } elseif (preg_match('/^(\d+(?:[.,]\d+)?)\s*(trăm|tram)\b/u', $clean, $m) === 1) {
                $numeric = (float) str_replace(',', '.', $m[1]) * 100;
            } elseif (preg_match('/^(\d{1,3}(?:[.,\s]\d{3})+)(?:\s+[\p{L}\/]+)?$/u', $clean, $m) === 1) {
                // Dạng phân tách hàng nghìn: "1.000", "1,000 cái", "10 000 tem"
                $numeric = (float) preg_replace('/[.,\s]/', '', $m[1]);
            } elseif (preg_match('/^(-?\d+(?:[.,]\d+)?)(?:\s+[\p{L}\/]+)?$/u', $clean, $m) === 1) {
                // Số thuần hoặc kèm 1 đơn vị đo ngắn: "500", "500 cái", "3.5 cm"
                $numeric = (float) str_replace(',', '.', $m[1]);
            }
        }

        if ($numeric === null || ! is_finite($numeric)) {
            return null;
        }

        if ($min !== null && $numeric < $min) {
            return null;
        }

        if ($max !== null && $numeric > $max) {
            return null;
        }

        if ($integerOnly) {
            return (int) round($numeric);
        }

        return floor($numeric) === $numeric ? (int) $numeric : $numeric;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa & kiểm tra số điện thoại Việt Nam (`03x/05x/07x/08x/09x` 10 số hoặc máy bàn `02x`).
     */
    private function coercePhone(mixed $raw): ?string
    {
        $digits = preg_replace('/[^\d+]/', '', (string) $raw) ?? '';
        if (str_starts_with($digits, '+84')) {
            $digits = '0' . substr($digits, 3);
        } elseif (str_starts_with($digits, '84') && strlen($digits) >= 11) {
            $digits = '0' . substr($digits, 2);
        }

        if (preg_match('/^0(?:[35789]\d{8}|2\d{8,9})$/', $digits) !== 1) {
            return null;
        }

        return $digits;
    }

    /**
     * @param  list<string>  $enum
     */
    private function matchEnumValue(string $value, array $enum): ?string
    {
        $needle = mb_strtolower(trim($value), 'UTF-8');
        foreach ($enum as $option) {
            if (mb_strtolower(trim($option), 'UTF-8') === $needle) {
                return $option;
            }
        }

        return null;
    }
}
