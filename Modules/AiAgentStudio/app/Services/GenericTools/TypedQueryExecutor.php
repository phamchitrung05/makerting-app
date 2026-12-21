<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

use Illuminate\Support\Str;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\QueryFilterDto;
use Modules\Core\DTOs\TypedQueryPlanDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thực thi truy vấn có kiểu (`filters` với `op`,
 * `sorts` có hướng, phân trang `cursor`/`has_more`) cho `studio.query_data`.
 * =====================================================================
 *
 * Tách riêng khỏi `StudioDataQueryExecutor` để giữ mỗi Service dưới 450
 * dòng theo `BACKEND_FOLDER_NAMING_STANDARD.md`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Entity hợp lệ + mảng tham số có kiểu + context đã kiểm quyền.
 * - OUTPUT: Mảng kết quả `{ok, status, entity, count, fields, includes, items, has_more, next_cursor, trace_id}`
 *           hoặc lỗi chuẩn `GenericToolResponse::error(...)`.
 * =====================================================================
 */
class TypedQueryExecutor
{
    private const MAX_TEXT_LENGTH = 1500;

    public function __construct(
        protected readonly FilterValidator $filterValidator,
        protected readonly CursorCodec $cursorCodec,
        protected readonly GenericToolConfig $config,
    ) {}

    /**
     * CHỨC NĂNG: Kiểm tra nghiêm ngặt và thực thi truy vấn có kiểu + cursor.
     *
     * @param  array<string, mixed>  $rawArgs
     * @return array<string, mixed>
     */
    public function execute(
        QueryableEntityContract $entity,
        string $entityKey,
        array $rawArgs,
        AgentExecutionContextContract $context,
        string $traceId,
    ): array {
        if (! ($entity instanceof SupportsTypedFiltersContract)) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_INVALID_OPERATION,
                "Nguồn dữ liệu '{$entityKey}' chưa hỗ trợ bộ lọc có toán tử (op) hoặc phân trang cursor.",
                $traceId,
                'entity'
            );
        }

        $fieldDefs = $entity->fieldDefinitions();
        $fieldsResult = $this->resolveStrictFields($rawArgs['fields'] ?? null, $entity, $fieldDefs);
        if (! $fieldsResult['ok']) {
            return GenericToolResponse::error($fieldsResult['code'], $fieldsResult['message'], $traceId, $fieldsResult['path']);
        }
        $selectedFields = $fieldsResult['fields'];

        $timezone = $this->config->defaultTimezone();
        $filterResult = $this->filterValidator->validate($rawArgs['filters'] ?? null, $fieldDefs, $timezone);
        if (! $filterResult['ok']) {
            return GenericToolResponse::error($filterResult['code'], $filterResult['message'], $traceId, $filterResult['path']);
        }
        /** @var list<QueryFilterDto> $filterDtos */
        $filterDtos = $filterResult['filters'];

        $sortResult = $this->resolveSorts($rawArgs['sorts'] ?? ($rawArgs['sort'] ?? null), $fieldDefs);
        if (! $sortResult['ok']) {
            return GenericToolResponse::error($sortResult['code'], $sortResult['message'], $traceId, $sortResult['path']);
        }
        /** @var list<array{field: string, direction: string}> $sorts */
        $sorts = $sortResult['sorts'];

        $effectiveMax = $this->config->effectiveMaxLimit($entity->maxPageSize());
        $requestedLimit = isset($rawArgs['limit']) ? (int) $rawArgs['limit'] : min($this->config->defaultLimit(), $effectiveMax);
        $limit = max(1, min($effectiveMax, $requestedLimit));

        $includes = $this->sanitizeIncludes($rawArgs['includes'] ?? null, $entity);
        $keyword = isset($rawArgs['keyword']) && is_string($rawArgs['keyword']) && trim($rawArgs['keyword']) !== ''
            ? trim($rawArgs['keyword'])
            : null;
        $rawFiltersForSig = array_map(static fn (QueryFilterDto $f): array => $f->toArray(), $filterDtos);
        if ($keyword !== null) {
            $rawFiltersForSig[] = ['field' => '__keyword__', 'op' => 'like', 'value' => $keyword];
        }
        $scopeHash = $this->buildScopeHash($context, $entityKey);

        $cursorValues = null;
        $rawCursor = isset($rawArgs['cursor']) && is_string($rawArgs['cursor']) ? trim($rawArgs['cursor']) : '';
        if ($rawCursor !== '') {
            $cursorValues = $this->cursorCodec->decode($rawCursor, $entityKey, $rawFiltersForSig, $sorts, $scopeHash);
            if ($cursorValues === null) {
                return GenericToolResponse::error(
                    GenericToolResponse::ERR_INVALID_CURSOR,
                    'Cursor phân trang không hợp lệ hoặc không khớp với bộ lọc/thứ tự hiện tại.',
                    $traceId,
                    'cursor'
                );
            }
        }

        $plan = new TypedQueryPlanDto(
            entity: $entityKey,
            fields: $selectedFields,
            filters: $filterDtos,
            includes: $includes,
            sorts: $sorts,
            limit: $limit,
            cursorValues: $cursorValues,
            timezone: $timezone,
            traceId: $traceId,
            context: $context,
            keyword: $keyword,
        );

        try {
            $rawRows = $entity->executeTypedQuery($plan);
        } catch (Throwable) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_SOURCE_ERROR,
                'Không thể thực thi truy vấn dữ liệu từ nguồn tại thời điểm này.',
                $traceId
            );
        }

        $hasMore = count($rawRows) > $limit;
        $pageRows = array_slice($rawRows, 0, $limit);
        $projectedRows = $this->projectRows($pageRows, $selectedFields, $includes);

        $nextCursor = null;
        if ($hasMore && $pageRows !== []) {
            $lastRow = $pageRows[count($pageRows) - 1];
            $lastValues = $this->extractCursorValues($lastRow, $sorts);
            if ($lastValues !== []) {
                $nextCursor = $this->cursorCodec->encode($entityKey, $rawFiltersForSig, $sorts, $scopeHash, $lastValues);
            }
        }

        return [
            'ok'          => true,
            'status'      => 'success',
            'entity'      => $entityKey,
            'count'       => count($projectedRows),
            'fields'      => $selectedFields,
            'includes'    => $includes,
            'items'       => $projectedRows,
            'has_more'    => $hasMore,
            'next_cursor' => $nextCursor,
            'timezone'    => $timezone,
            'trace_id'    => $traceId,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fieldDefs
     * @return array{ok: true, fields: list<string>}|array{ok: false, code: string, path: string, message: string}
     */
    protected function resolveStrictFields(mixed $rawFields, QueryableEntityContract $entity, array $fieldDefs): array
    {
        if ($rawFields === null || $rawFields === []) {
            $defaults = array_values(array_filter(
                $entity->defaultFields(),
                static fn (string $f): bool => isset($fieldDefs[$f]) && ($fieldDefs[$f]['selectable'] ?? true)
            ));

            if ($defaults !== []) {
                return ['ok' => true, 'fields' => $defaults];
            }

            $allSelectable = array_keys(array_filter(
                $fieldDefs,
                static fn (array $def): bool => (bool) ($def['selectable'] ?? true)
            ));

            return ['ok' => true, 'fields' => $allSelectable];
        }

        if (is_string($rawFields)) {
            $rawFields = array_map('trim', explode(',', $rawFields));
        }

        if (! is_array($rawFields) || ! array_is_list($rawFields)) {
            return [
                'ok'      => false,
                'code'    => GenericToolResponse::ERR_INVALID_INPUT,
                'path'    => 'fields',
                'message' => 'Tham số "fields" phải là mảng danh sách tên trường.',
            ];
        }

        $clean = [];
        foreach ($rawFields as $idx => $field) {
            $name = is_string($field) ? trim($field) : '';
            if ($name === '' || ! isset($fieldDefs[$name]) || ! ($fieldDefs[$name]['selectable'] ?? true)) {
                return [
                    'ok'      => false,
                    'code'    => GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    'path'    => "fields.{$idx}",
                    'message' => "Trường '{$name}' không tồn tại hoặc không được phép đọc.",
                ];
            }
            $clean[] = $name;
        }

        return ['ok' => true, 'fields' => array_values(array_unique($clean))];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fieldDefs
     * @return array{ok: true, sorts: list<array{field: string, direction: string}>}|array{ok: false, code: string, path: string, message: string}
     */
    protected function resolveSorts(mixed $rawSorts, array $fieldDefs): array
    {
        if ($rawSorts === null || $rawSorts === '' || $rawSorts === []) {
            return ['ok' => true, 'sorts' => []];
        }

        if (is_string($rawSorts)) {
            $trimmed = trim($rawSorts);
            $rawSorts = [[
                'field'     => ltrim($trimmed, '-'),
                'direction' => str_starts_with($trimmed, '-') ? 'desc' : 'asc',
            ]];
        }

        if (! is_array($rawSorts) || ! array_is_list($rawSorts)) {
            return [
                'ok'      => false,
                'code'    => GenericToolResponse::ERR_INVALID_INPUT,
                'path'    => 'sorts',
                'message' => 'Tham số "sorts" phải là mảng {field, direction}.',
            ];
        }

        $maxSorts = $this->config->maxSorts();
        if (count($rawSorts) > $maxSorts) {
            return [
                'ok'      => false,
                'code'    => GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED,
                'path'    => 'sorts',
                'message' => "Số lượng khóa sắp xếp vượt quá giới hạn tối đa ({$maxSorts}).",
            ];
        }

        $sorts = [];
        foreach ($rawSorts as $idx => $entry) {
            if (! is_array($entry)) {
                return [
                    'ok'      => false,
                    'code'    => GenericToolResponse::ERR_INVALID_INPUT,
                    'path'    => "sorts.{$idx}",
                    'message' => 'Mỗi khóa sắp xếp phải là object {field, direction}.',
                ];
            }

            $field = trim((string) ($entry['field'] ?? ''));
            $dir = strtolower(trim((string) ($entry['direction'] ?? 'asc')));

            if ($field === '' || ! isset($fieldDefs[$field]) || empty($fieldDefs[$field]['sortable'])) {
                return [
                    'ok'      => false,
                    'code'    => GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    'path'    => "sorts.{$idx}.field",
                    'message' => "Trường '{$field}' không được phép sắp xếp.",
                ];
            }

            if (! in_array($dir, ['asc', 'desc'], true)) {
                return [
                    'ok'      => false,
                    'code'    => GenericToolResponse::ERR_INVALID_INPUT,
                    'path'    => "sorts.{$idx}.direction",
                    'message' => "Hướng sắp xếp '{$dir}' không hợp lệ (chỉ nhận 'asc' hoặc 'desc').",
                ];
            }

            $sorts[] = ['field' => $field, 'direction' => $dir];
        }

        return ['ok' => true, 'sorts' => $sorts];
    }

    /**
     * @return list<string>
     */
    protected function sanitizeIncludes(mixed $rawIncludes, QueryableEntityContract $entity): array
    {
        $allowedKeys = array_keys($entity->allowedIncludes());
        if ($allowedKeys === [] || ! is_array($rawIncludes)) {
            return [];
        }

        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($i): string => trim((string) $i),
            $rawIncludes
        ))));

        return array_values(array_intersect($clean, $allowedKeys));
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $fields
     * @param  list<string>  $includes
     * @return list<array<string, mixed>>
     */
    protected function projectRows(array $rows, array $fields, array $includes): array
    {
        $kept = array_flip(array_merge($fields, $includes));
        $projected = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $item = [];
            foreach ($row as $key => $val) {
                if (! isset($kept[(string) $key])) {
                    continue;
                }
                $item[$key] = is_string($val) ? Str::limit($val, self::MAX_TEXT_LENGTH, '...') : $val;
            }
            $projected[] = $item;
        }

        return $projected;
    }

    /**
     * @param  array<string, mixed>  $lastRow
     * @param  list<array{field: string, direction: string}>  $sorts
     * @return array<string, mixed>
     */
    protected function extractCursorValues(array $lastRow, array $sorts): array
    {
        $values = [];
        foreach ($sorts as $sort) {
            $field = $sort['field'];
            if (array_key_exists($field, $lastRow)) {
                $values[$field] = $lastRow[$field];
            }
        }

        if (array_key_exists('id', $lastRow)) {
            $values['id'] = $lastRow['id'];
        }

        return $values;
    }

    protected function buildScopeHash(AgentExecutionContextContract $context, string $entityKey): string
    {
        return hash('sha256', implode('|', [
            (string) ($context->userId() ?? 'anon'),
            (string) ($context->variable('agent_code') ?? ''),
            (string) ($context->channelGroupId() ?? ''),
            $entityKey,
        ]));
    }
}
