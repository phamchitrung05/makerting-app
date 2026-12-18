<?php

namespace Modules\Core\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Engine dùng chung áp dụng danh sách điều kiện lọc chuẩn lên Eloquent Query.
 * =====================================================================
 *
 * Giúp các module chỉ cần khai báo mảng rule `['key', 'column', 'operator', 'callback']`
 * thay vì lặp lại các khối `if ($request->filled(...))` ở mọi Controller.
 * Chỉ dùng các `column` nội bộ đã khai báo trong code (tuyệt đối không đọc tên cột từ input).
 * =====================================================================
 */
class TableFilterApplier
{
    /**
     * CHỨC NĂNG: Áp dụng từng filter rule hợp lệ từ `Request` lên Eloquent `Builder`.
     *
     * @param  list<array<string, mixed>>  $definitions
     */
    public static function apply(Builder $query, Request $request, array $definitions): Builder
    {
        foreach ($definitions as $def) {
            $key = (string) ($def['key'] ?? '');
            if ($key === '' || ! $request->has($key)) {
                continue;
            }

            $raw = $request->query($key);
            if ($raw === null) {
                continue;
            }

            if (is_string($raw)) {
                $raw = trim($raw);
                if ($raw === '' || $raw === 'all') {
                    continue;
                }
            } elseif (is_array($raw) && $raw === []) {
                continue;
            }

            if (isset($def['callback']) && is_callable($def['callback'])) {
                ($def['callback'])($query, $raw);
                continue;
            }

            $column = (string) ($def['column'] ?? $key);
            $operator = (string) ($def['operator'] ?? 'eq');

            match ($operator) {
                'eq'       => $query->where($column, $raw),
                'int'      => is_numeric($raw) ? $query->where($column, (int) $raw) : null,
                'like'     => $query->where($column, 'like', '%' . (string) $raw . '%'),
                'in'       => $query->whereIn($column, is_array($raw) ? $raw : array_filter(array_map('trim', explode(',', (string) $raw)))),
                'date_gte' => self::applyDateBoundary($query, $column, '>=', (string) $raw),
                'date_lte' => self::applyDateBoundary($query, $column, '<=', (string) $raw),
                'gte'      => is_numeric($raw) ? $query->where($column, '>=', (float) $raw) : null,
                'lte'      => is_numeric($raw) ? $query->where($column, '<=', (float) $raw) : null,
                'boolean'  => self::applyBoolean($query, $column, $raw),
                default    => $query->where($column, $raw),
            };
        }

        return $query;
    }

    private static function applyDateBoundary(Builder $query, string $column, string $comparison, string $raw): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            return;
        }

        $query->whereDate($column, $comparison, $raw);
    }

    private static function applyBoolean(Builder $query, string $column, mixed $raw): void
    {
        $parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($parsed !== null) {
            $query->where($column, $parsed);
        }
    }
}
