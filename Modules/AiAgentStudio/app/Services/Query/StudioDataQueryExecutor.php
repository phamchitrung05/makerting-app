<?php

namespace Modules\AiAgentStudio\Services\Query;

use Illuminate\Support\Str;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolResponse;
use Modules\AiAgentStudio\Services\GenericTools\TypedQueryExecutor;
use Modules\AiAgentStudio\Services\StudioUserPermissionChecker;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\DTOs\QueryEntityRequestDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi truy vấn dữ liệu chuẩn hóa & an toàn 4 lớp
 * (`StudioDataQueryExecutor`) cho Meta-Tool `studio.query_data`.
 * =====================================================================
 *
 * Bảo vệ tuyệt đối khi LLM tra cứu dữ liệu đa module:
 * 1. Khóa phạm vi `allowed_query_entities` đã cấu hình trên từng `AiAgent`.
 * 2. Kiểm tra quyền Spatie (`guard = admin`) theo `requiredPermission()` của entity.
 * 3. Lọc whitelist `fields`, `filters`, `includes`, `sort` và giới hạn `limit` (1..20).
 * 4. Field projection + cắt gọn chuỗi quá dài trên kết quả cuối cùng.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(QueryableEntityRegistryContract): inject Registry các nguồn dữ liệu đọc.
 * - execute(array, AgentExecutionContextContract): kiểm quyền 4 lớp, chuẩn hóa tham số và gọi entity.
 * - resolveAllowedEntities() / isAuthorized()   : trích phạm vi entity cho phép & kiểm quyền Spatie guard `admin`.
 * - sanitizeFields() / sanitizeIncludes() / sanitizeFilters() / sanitizeSort(): lọc whitelist đầu vào.
 * - projectRows()                               : chiếu đúng cột/relation cho phép và cắt chuỗi quá dài.
 * - normalizeStringList() / cleanScalarId() / nullableTrim(): chuẩn hóa kiểu dữ liệu thô từ LLM.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Mảng tham số thô từ `QuerySystemDataTool` + `AgentExecutionContextContract`.
 * - OUTPUT: Mảng chuẩn hóa `{ok, entity, count, fields, includes, items}` hoặc `{ok: false, error, message}`.
 * =====================================================================
 */
class StudioDataQueryExecutor
{
    public const DEFAULT_LIMIT = 8;

    public const MAX_LIMIT = 20;

    private const MAX_TEXT_LIST = 1500;

    private const MAX_TEXT_SINGLE = 4000;

    /**
     * CHỨC NĂNG: Khởi tạo bộ thực thi truy vấn với `QueryableEntityRegistryContract`.
     * INPUT: QueryableEntityRegistryContract $registry. OUTPUT: void.
     */
    public function __construct(
        protected readonly QueryableEntityRegistryContract $registry,
        protected readonly ?TypedQueryExecutor $typedQueryExecutor = null,
    ) {}

    /**
     * CHỨC NĂNG: Thực thi yêu cầu truy vấn từ LLM (hoặc caller nội bộ) và trả mảng kết quả sạch.
     *
     * @param  array<string, mixed>  $rawArgs
     * @return array<string, mixed>
     */
    public function execute(array $rawArgs, AgentExecutionContextContract $context): array
    {
        $traceId = GenericToolResponse::resolveTraceId($context);
        $entityKey = strtolower(trim((string) ($rawArgs['entity'] ?? ($rawArgs['resource'] ?? ''))));
        if ($entityKey === '') {
            return [
                'ok'       => false,
                'error'    => 'missing_entity',
                'message'  => 'Thiếu tham số bắt buộc "entity" (tên nguồn dữ liệu cần tra cứu).',
                'trace_id' => $traceId,
            ];
        }

        $allowAny = (bool) $context->variable('allow_any_query_entity', false);
        $allowedEntities = $this->resolveAllowedEntities($context);

        if (! $allowAny && ! in_array($entityKey, $allowedEntities, true)) {
            return [
                'ok'               => false,
                'error'            => 'entity_not_allowed',
                'entity'           => $entityKey,
                'allowed_entities' => $allowedEntities,
                'message'          => "Agent hiện tại không được cấp quyền tra cứu nguồn dữ liệu '{$entityKey}'.",
                'trace_id'         => $traceId,
            ];
        }

        $entity = $this->registry->get($entityKey);
        if ($entity === null) {
            return [
                'ok'       => false,
                'error'    => 'entity_not_found',
                'entity'   => $entityKey,
                'message'  => "Nguồn dữ liệu '{$entityKey}' chưa được đăng ký trong hệ thống.",
                'trace_id' => $traceId,
            ];
        }

        $requiredPermission = $entity->requiredPermission();
        if ($requiredPermission !== null && $requiredPermission !== '' && ! $this->isAuthorized($requiredPermission, $context)) {
            return [
                'ok'                  => false,
                'error'               => 'permission_denied',
                'entity'              => $entityKey,
                'required_permission' => $requiredPermission,
                'message'             => "Người dùng hiện tại không có quyền '{$requiredPermission}' để đọc dữ liệu '{$entityKey}'.",
                'trace_id'            => $traceId,
            ];
        }

        if ($this->shouldUseTypedMode($rawArgs, $entity)) {
            $typedExecutor = $this->typedQueryExecutor
                ?? (app()->bound(TypedQueryExecutor::class) ? app(TypedQueryExecutor::class) : null);

            if ($typedExecutor !== null) {
                return $typedExecutor->execute($entity, $entityKey, $rawArgs, $context, $traceId);
            }
        }

        $selectedFields = $this->sanitizeFields($rawArgs['fields'] ?? null, $entity);
        $selectedIncludes = $this->sanitizeIncludes($rawArgs['includes'] ?? null, $entity);
        $cleanFilters = $this->sanitizeFilters($rawArgs['filters'] ?? ($rawArgs['filters_json'] ?? null), $entity);
        $cleanSort = $this->sanitizeSort($rawArgs['sort'] ?? null, $entity);

        $id = $this->cleanScalarId($rawArgs['id'] ?? null);
        $code = $this->nullableTrim($rawArgs['code'] ?? null);
        $keyword = $this->nullableTrim($rawArgs['keyword'] ?? null);
        $isSingle = $id !== null || $code !== null;

        $requestedLimit = isset($rawArgs['limit']) ? (int) $rawArgs['limit'] : self::DEFAULT_LIMIT;
        $limit = $isSingle ? 1 : max(1, min(self::MAX_LIMIT, $requestedLimit));

        $requestDto = new QueryEntityRequestDto(
            entity: $entityKey,
            id: $id,
            code: $code,
            keyword: $keyword,
            filters: $cleanFilters,
            fields: $selectedFields,
            includes: $selectedIncludes,
            sort: $cleanSort,
            limit: $limit,
            context: $context,
        );

        $rawRows = $entity->executeQuery($requestDto);
        $projectedRows = $this->projectRows(
            rows: array_slice($rawRows, 0, $limit),
            allowedFieldKeys: $selectedFields,
            allowedIncludeKeys: $selectedIncludes,
            maxTextLength: $isSingle ? self::MAX_TEXT_SINGLE : self::MAX_TEXT_LIST,
        );

        return [
            'ok'       => true,
            'entity'   => $entityKey,
            'count'    => count($projectedRows),
            'fields'   => $selectedFields,
            'includes' => $selectedIncludes,
            'items'    => $projectedRows,
            'has_more' => count($rawRows) > $limit,
            'trace_id' => $traceId,
        ];
    }

    /**
     * CHỨC NĂNG: Phát hiện caller đang dùng chế độ truy vấn có kiểu (`filters` dạng list [{field,op,value}],
     * `sorts` mảng hoặc `cursor`). Giữ nguyên chế độ cũ khi `filters` là map key-value phẳng (`['status' => 'active']`).
     *
     * @param  array<string, mixed>  $rawArgs
     */
    protected function shouldUseTypedMode(array $rawArgs, QueryableEntityContract $entity): bool
    {
        if (array_key_exists('sorts', $rawArgs)) {
            return true;
        }

        if (isset($rawArgs['cursor']) && is_string($rawArgs['cursor']) && trim($rawArgs['cursor']) !== '') {
            return true;
        }

        if (array_key_exists('filters', $rawArgs)) {
            $filters = $rawArgs['filters'];
            if (! is_array($filters) || ! array_is_list($filters)) {
                return false;
            }

            return $filters !== [] || $entity instanceof \Modules\Core\Contracts\SupportsTypedFiltersContract;
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Trích danh sách mã entity Agent được phép đọc từ Context.
     *
     * @return list<string>
     */
    protected function resolveAllowedEntities(AgentExecutionContextContract $context): array
    {
        $raw = $context->variable('allowed_query_entities');
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($item): string => strtolower(trim((string) $item)),
            $raw
        ))));
    }

    /**
     * CHỨC NĂNG: Lọc danh sách trường cần lấy theo whitelist `allowedFields()` (fallback `defaultFields()`).
     * INPUT: mixed $rawFields, QueryableEntityContract $entity. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function sanitizeFields(mixed $rawFields, QueryableEntityContract $entity): array
    {
        $allowedMap = $entity->allowedFields();
        $allowedKeys = array_keys($allowedMap);
        $requested = $this->normalizeStringList($rawFields);

        if ($requested !== []) {
            $filtered = array_values(array_intersect($requested, $allowedKeys));
            if ($filtered !== []) {
                return $filtered;
            }
        }

        $defaults = array_values(array_intersect($entity->defaultFields(), $allowedKeys));

        return $defaults !== [] ? $defaults : $allowedKeys;
    }

    /**
     * CHỨC NĂNG: Lọc danh sách quan hệ `includes` hợp lệ theo `allowedIncludes()`.
     * INPUT: mixed $rawIncludes, QueryableEntityContract $entity. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function sanitizeIncludes(mixed $rawIncludes, QueryableEntityContract $entity): array
    {
        $allowedIncludeKeys = array_keys($entity->allowedIncludes());
        if ($allowedIncludeKeys === []) {
            return [];
        }

        $requested = $this->normalizeStringList($rawIncludes);

        return array_values(array_intersect($requested, $allowedIncludeKeys));
    }

    /**
     * CHỨC NĂNG: Giải mã & lọc các cặp điều kiện lọc theo whitelist `allowedFilters()`.
     * INPUT: mixed $rawFilters, QueryableEntityContract $entity. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    protected function sanitizeFilters(mixed $rawFilters, QueryableEntityContract $entity): array
    {
        $allowedFilterKeys = array_keys($entity->allowedFilters());
        if ($allowedFilterKeys === []) {
            return [];
        }

        if (is_string($rawFilters)) {
            $trimmed = trim($rawFilters);
            if ($trimmed === '') {
                return [];
            }

            $decoded = json_decode($trimmed, true);
            $rawFilters = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($rawFilters)) {
            return [];
        }

        $clean = [];
        foreach ($rawFilters as $key => $val) {
            $cleanKey = trim((string) $key);
            if ($cleanKey === '' || ! in_array($cleanKey, $allowedFilterKeys, true)) {
                continue;
            }

            if ($val === null || (is_string($val) && trim($val) === '')) {
                continue;
            }

            $clean[$cleanKey] = $val;
        }

        return $clean;
    }

    /**
     * CHỨC NĂNG: Kiểm tra và chuẩn hóa chuỗi sắp xếp (hỗ trợ tiền tố `-` giảm dần) theo `allowedSorts()`.
     * INPUT: mixed $rawSort, QueryableEntityContract $entity. OUTPUT: ?string.
     */
    protected function sanitizeSort(mixed $rawSort, QueryableEntityContract $entity): ?string
    {
        $sort = trim((string) ($rawSort ?? ''));
        if ($sort === '') {
            return null;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        if ($col === '' || ! in_array($col, $entity->allowedSorts(), true)) {
            return null;
        }

        return ($desc ? '-' : '') . $col;
    }

    /**
     * CHỨC NĂNG: Ép whitelist cột & relation lên từng dòng đầu ra và cắt gọn chuỗi quá dài.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<string>  $allowedFieldKeys
     * @param  list<string>  $allowedIncludeKeys
     * @return list<array<string, mixed>>
     */
    protected function projectRows(
        array $rows,
        array $allowedFieldKeys,
        array $allowedIncludeKeys,
        int $maxTextLength,
    ): array {
        $keptKeys = array_flip(array_merge($allowedFieldKeys, $allowedIncludeKeys));
        $projected = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $item = [];
            foreach ($row as $key => $value) {
                if (! isset($keptKeys[(string) $key])) {
                    continue;
                }

                $item[$key] = is_string($value)
                    ? Str::limit($value, $maxTextLength, '...')
                    : $value;
            }

            $projected[] = $item;
        }

        return $projected;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa đầu vào dạng chuỗi phân tách dấu phẩy hoặc mảng thành danh sách chuỗi sạch không trùng.
     * INPUT: mixed $raw. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    protected function normalizeStringList(mixed $raw): array
    {
        if (is_string($raw)) {
            $parts = array_map('trim', explode(',', $raw));

            return array_values(array_unique(array_filter($parts, static fn (string $s): bool => $s !== '')));
        }

        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $raw
        ), static fn (string $s): bool => $s !== '')));
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa ID số nguyên dương từ input thô (trả null nếu không hợp lệ).
     * INPUT: mixed $value. OUTPUT: int|string|null.
     */
    protected function cleanScalarId(mixed $value): int|string|null
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '' || ! ctype_digit($trimmed)) {
                return null;
            }

            $parsed = (int) $trimmed;

            return $parsed > 0 ? $parsed : null;
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Cắt khoảng trắng chuỗi và trả null nếu rỗng.
     * INPUT: mixed $value. OUTPUT: ?string.
     */
    protected function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * CHỨC NĂNG: Kiểm tra quyền Spatie (`guard = admin`) của `context->userId()` trước khi đọc entity.
     * INPUT: string $permission, AgentExecutionContextContract $context. OUTPUT: bool.
     */
    protected function isAuthorized(string $permission, AgentExecutionContextContract $context): bool
    {
        return StudioUserPermissionChecker::allows($permission, $context);
    }
}
