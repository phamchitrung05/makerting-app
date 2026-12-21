<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

use Modules\Core\DTOs\QueryFilterDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm tra nghiêm ngặt mảng điều kiện lọc có kiểu
 * (`[{field, op, value}]`) theo khai báo `fieldDefinitions()` của entity.
 * =====================================================================
 *
 * Bảo vệ tuyệt đối trước khi chạm DB:
 * - Chặn vượt `max_filters` và `max_in_values` (`QUERY_LIMIT_EXCEEDED`).
 * - Chặn thuộc tính lạ ngoài `field`, `op`, `value` (`INVALID_FILTER`).
 * - Chặn trường không tồn tại / không mở filter (`FIELD_FORBIDDEN`).
 * - Chặn toán tử `op` lạ hoặc không khai báo trên trường (`INVALID_FILTER`).
 * - Kiểm tra kiểu giá trị (`integer`, `float`, `string`, `boolean`, `datetime`) và `enum`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng filter thô, `fieldDefinitions`, `timezone`.
 * - OUTPUT: `{ok: true, filters: list<QueryFilterDto>}` hoặc `{ok: false, code, path, message}`.
 * =====================================================================
 */
class FilterValidator
{
    private const ALLOWED_FILTER_KEYS = ['field', 'op', 'value'];

    public function __construct(
        protected readonly GenericToolConfig $config,
        protected readonly DateRangeResolver $dateResolver,
    ) {}

    /**
     * CHỨC NĂNG: Xác thực và chuyển danh sách filter thô thành `list<QueryFilterDto>`.
     *
     * @param  array<string, array<string, mixed>>  $fieldDefs
     * @return array{ok: true, filters: list<QueryFilterDto>}|array{ok: false, code: string, path: string, message: string}
     */
    public function validate(mixed $rawFilters, array $fieldDefs, string $timezone): array
    {
        if ($rawFilters === null) {
            return ['ok' => true, 'filters' => []];
        }

        if (! is_array($rawFilters) || ! array_is_list($rawFilters)) {
            return $this->fail(GenericToolResponse::ERR_INVALID_FILTER, 'filters', 'Tham số "filters" phải là mảng danh sách các điều kiện {field, op, value}.');
        }

        $maxFilters = $this->config->maxFilters();
        if (count($rawFilters) > $maxFilters) {
            return $this->fail(
                GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED,
                'filters',
                "Số lượng bộ lọc vượt quá giới hạn tối đa ({$maxFilters})."
            );
        }

        $dtos = [];
        foreach ($rawFilters as $index => $entry) {
            $path = "filters.{$index}";
            if (! is_array($entry) || array_is_list($entry)) {
                return $this->fail(GenericToolResponse::ERR_INVALID_FILTER, $path, 'Mỗi điều kiện lọc phải là object {field, op, value}.');
            }

            $extraKeys = array_diff(array_keys($entry), self::ALLOWED_FILTER_KEYS);
            if ($extraKeys !== []) {
                return $this->fail(
                    GenericToolResponse::ERR_INVALID_FILTER,
                    $path,
                    'Bộ lọc chứa thuộc tính không hợp lệ: ' . implode(', ', array_map('strval', $extraKeys)) . '.'
                );
            }

            $field = trim((string) ($entry['field'] ?? ''));
            $op = strtolower(trim((string) ($entry['op'] ?? '')));

            if ($field === '' || ! isset($fieldDefs[$field])) {
                return $this->fail(
                    GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    "{$path}.field",
                    "Trường '{$field}' không tồn tại hoặc không được phép truy vấn."
                );
            }

            $def = $fieldDefs[$field];
            $allowedOps = is_array($def['filter_ops'] ?? null) ? array_map('strval', $def['filter_ops']) : [];
            if ($allowedOps === []) {
                return $this->fail(
                    GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    "{$path}.field",
                    "Trường '{$field}' không cho phép lọc dữ liệu."
                );
            }

            if (! in_array($op, QueryFilterDto::SUPPORTED_OPS, true) || ! in_array($op, $allowedOps, true)) {
                return $this->fail(
                    GenericToolResponse::ERR_INVALID_FILTER,
                    "{$path}.op",
                    "Toán tử '{$op}' không hợp lệ cho trường '{$field}'. Hỗ trợ: " . implode(', ', $allowedOps) . '.'
                );
            }

            if (! array_key_exists('value', $entry)) {
                return $this->fail(GenericToolResponse::ERR_INVALID_FILTER, "{$path}.value", 'Thiếu giá trị "value" trong bộ lọc.');
            }

            $valueResult = $this->validateValue($entry['value'], $op, $def, $timezone, "{$path}.value");
            if (! $valueResult['ok']) {
                return $valueResult;
            }

            $dtos[] = new QueryFilterDto($field, $op, $valueResult['value']);
        }

        return ['ok' => true, 'filters' => $dtos];
    }

    /**
     * CHỨC NĂNG: Kiểm tra kiểu dữ liệu, enum và giới hạn mảng `in` cho giá trị filter.
     *
     * @param  array<string, mixed>  $def
     * @return array{ok: true, value: mixed}|array{ok: false, code: string, path: string, message: string}
     */
    protected function validateValue(mixed $value, string $op, array $def, string $timezone, string $path): array
    {
        $type = strtolower(trim((string) ($def['type'] ?? 'string')));
        $enum = is_array($def['enum'] ?? null) && $def['enum'] !== [] ? $def['enum'] : null;

        if ($op === QueryFilterDto::OP_IN) {
            if (! is_array($value) || ! array_is_list($value) || $value === []) {
                return $this->fail(GenericToolResponse::ERR_INVALID_FILTER, $path, 'Toán tử "in" yêu cầu mảng giá trị không rỗng.');
            }

            $maxIn = $this->config->maxInValues();
            if (count($value) > $maxIn) {
                return $this->fail(GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED, $path, "Toán tử \"in\" vượt quá giới hạn ({$maxIn} giá trị).");
            }

            $normalized = [];
            foreach ($value as $idx => $item) {
                $itemRes = $this->validateScalar($item, $type, $enum, $timezone, "{$path}.{$idx}");
                if (! $itemRes['ok']) {
                    return $itemRes;
                }
                $normalized[] = $itemRes['value'];
            }

            return ['ok' => true, 'value' => $normalized];
        }

        if (in_array($op, [QueryFilterDto::OP_GT, QueryFilterDto::OP_GTE, QueryFilterDto::OP_LT], true)
            && ! in_array($type, ['integer', 'float', 'datetime'], true)) {
            return $this->fail(GenericToolResponse::ERR_INVALID_FILTER, $path, "Toán tử '{$op}' chỉ áp dụng cho kiểu số hoặc thời gian.");
        }

        return $this->validateScalar($value, $type, $enum, $timezone, $path);
    }

    /**
     * CHỨC NĂNG: Kiểm tra 1 giá trị đơn theo kiểu dữ liệu & enum.
     *
     * @param  list<mixed>|null  $enum
     * @return array{ok: true, value: mixed}|array{ok: false, code: string, path: string, message: string}
     */
    protected function validateScalar(mixed $value, string $type, ?array $enum, string $timezone, string $path): array
    {
        $parsed = match ($type) {
            'integer'  => is_int($value) ? $value : null,
            'float'    => (is_int($value) || is_float($value)) && is_finite((float) $value) ? (float) $value : null,
            'string'   => is_string($value) ? $value : null,
            'boolean'  => is_bool($value) ? $value : null,
            'datetime' => $this->dateResolver->parseDateTime($value, $timezone)?->toIso8601String(),
            default    => null,
        };

        if ($parsed === null) {
            return $this->fail(
                GenericToolResponse::ERR_INVALID_FILTER,
                $path,
                "Giá trị lọc không đúng kiểu '{$type}'."
            );
        }

        if ($enum !== null && ! in_array($parsed, $enum, true)) {
            return $this->fail(
                GenericToolResponse::ERR_INVALID_FILTER,
                $path,
                'Giá trị không nằm trong danh sách enum hợp lệ.'
            );
        }

        return ['ok' => true, 'value' => $parsed];
    }

    /**
     * @return array{ok: false, code: string, path: string, message: string}
     */
    protected function fail(string $code, string $path, string $message): array
    {
        return [
            'ok'      => false,
            'code'    => $code,
            'path'    => $path,
            'message' => $message,
        ];
    }
}
