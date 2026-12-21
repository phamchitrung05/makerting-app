<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

use Modules\AiAgentStudio\Services\StudioUserPermissionChecker;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\SupportsAggregationContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\AggregatePlanDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi tổng hợp số liệu động (`AggregateExecutor`)
 * cho Generic Tool `studio.aggregate_data` (`count`, `sum`, `group_by`).
 * =====================================================================
 *
 * Bảo vệ nghiêm ngặt:
 * 1. Kiểm tra `allowed_query_entities` & quyền Spatie (trả lỗi, KHÔNG trả 0).
 * 2. Kiểm tra entity triển khai `SupportsAggregationContract` & `SupportsTypedFiltersContract`.
 * 3. Xác thực `operation` (`count` cấm truyền `field`; `sum` bắt buộc trường có `aggregate_ops` chứa `sum`).
 * 4. Xác thực `filters` qua `FilterValidator` và `group_by` (`groupable`, trần `max_groups`).
 * 5. Nếu kết quả `groups` vượt `max_groups` → trả `QUERY_LIMIT_EXCEEDED` (không trả tổng thiếu).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$rawArgs` (`resource`, `operation`, `field`, `filters`, `group_by`) + context.
 * - OUTPUT: Mảng chuẩn `GenericToolResponse::success(...)` hoặc `error(...)`.
 * =====================================================================
 */
class AggregateExecutor
{
    public function __construct(
        protected readonly QueryableEntityRegistryContract $registry,
        protected readonly FilterValidator $filterValidator,
        protected readonly GenericToolConfig $config,
    ) {}

    /**
     * CHỨC NĂNG: Thực thi yêu cầu tổng hợp số liệu an toàn.
     *
     * @param  array<string, mixed>  $rawArgs
     * @return array<string, mixed>
     */
    public function execute(array $rawArgs, ?AgentExecutionContextContract $context): array
    {
        $traceId = GenericToolResponse::resolveTraceId($context);
        if ($context === null) {
            return GenericToolResponse::error(GenericToolResponse::ERR_TOOL_FORBIDDEN, 'Thiếu ngữ cảnh thực thi để kiểm quyền.', $traceId);
        }

        $resourceKey = strtolower(trim((string) ($rawArgs['resource'] ?? ($rawArgs['entity'] ?? ''))));
        if ($resourceKey === '') {
            return GenericToolResponse::error(GenericToolResponse::ERR_INVALID_INPUT, 'Thiếu tham số bắt buộc "resource".', $traceId, 'resource');
        }

        $allowAny = (bool) $context->variable('allow_any_query_entity', false);
        $allowedEntities = $this->resolveAllowedEntities($context);

        if (! $allowAny && ! in_array($resourceKey, $allowedEntities, true)) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_RESOURCE_UNAVAILABLE,
                "Nguồn dữ liệu '{$resourceKey}' không khả dụng cho Agent hiện tại.",
                $traceId,
                'resource'
            );
        }

        $entity = $this->registry->get($resourceKey);
        if ($entity === null) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_RESOURCE_UNAVAILABLE,
                "Nguồn dữ liệu '{$resourceKey}' không khả dụng.",
                $traceId,
                'resource'
            );
        }

        $requiredPermission = $entity->requiredPermission();
        if ($requiredPermission !== null && $requiredPermission !== '' && ! StudioUserPermissionChecker::allows($requiredPermission, $context)) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_TOOL_FORBIDDEN,
                "Người dùng hiện tại không có quyền '{$requiredPermission}' để thống kê dữ liệu '{$resourceKey}'.",
                $traceId,
                'resource'
            );
        }

        if (! ($entity instanceof SupportsAggregationContract) || ! ($entity instanceof SupportsTypedFiltersContract)) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_INVALID_OPERATION,
                "Nguồn dữ liệu '{$resourceKey}' chưa hỗ trợ tổng hợp số liệu động.",
                $traceId,
                'resource'
            );
        }

        $operation = strtolower(trim((string) ($rawArgs['operation'] ?? '')));
        $supportedOps = $entity->supportedOperations();
        if (! in_array($operation, AggregatePlanDto::SUPPORTED_OPERATIONS, true) || ! in_array($operation, $supportedOps, true)) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_INVALID_OPERATION,
                "Phép tổng hợp '{$operation}' không được hỗ trợ trên '{$resourceKey}'.",
                $traceId,
                'operation'
            );
        }

        $fieldDefs = $entity->fieldDefinitions();
        $field = isset($rawArgs['field']) && is_string($rawArgs['field']) && trim($rawArgs['field']) !== ''
            ? trim($rawArgs['field'])
            : null;

        if ($operation === AggregatePlanDto::OP_COUNT && $field !== null) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_INVALID_INPUT,
                'Phép "count" đếm bản ghi logic và không nhận tham số "field".',
                $traceId,
                'field'
            );
        }

        if ($operation === AggregatePlanDto::OP_SUM) {
            if ($field === null || ! isset($fieldDefs[$field])) {
                return GenericToolResponse::error(
                    GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    "Trường '{$field}' không tồn tại hoặc không được phép cộng tổng.",
                    $traceId,
                    'field'
                );
            }

            $aggOps = is_array($fieldDefs[$field]['aggregate_ops'] ?? null)
                ? array_map('strval', $fieldDefs[$field]['aggregate_ops'])
                : [];
            if (! in_array(AggregatePlanDto::OP_SUM, $aggOps, true)) {
                return GenericToolResponse::error(
                    GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    "Trường '{$field}' không hỗ trợ phép tổng 'sum'.",
                    $traceId,
                    'field'
                );
            }
        }

        $groupBy = $this->normalizeGroupBy($rawArgs['group_by'] ?? []);
        if ($groupBy === false) {
            return GenericToolResponse::error(GenericToolResponse::ERR_INVALID_INPUT, 'Tham số "group_by" phải là mảng tên trường.', $traceId, 'group_by');
        }

        if (count($groupBy) > 1) {
            return GenericToolResponse::error(GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED, 'Bản hiện tại chỉ hỗ trợ tối đa 1 trường "group_by".', $traceId, 'group_by');
        }

        foreach ($groupBy as $groupField) {
            if (! isset($fieldDefs[$groupField]) || empty($fieldDefs[$groupField]['groupable'])) {
                return GenericToolResponse::error(
                    GenericToolResponse::ERR_FIELD_FORBIDDEN,
                    "Trường '{$groupField}' không được phép gom nhóm (group_by).",
                    $traceId,
                    'group_by'
                );
            }
        }

        $timezone = $this->config->defaultTimezone();
        $filterResult = $this->filterValidator->validate($rawArgs['filters'] ?? null, $fieldDefs, $timezone);
        if (! $filterResult['ok']) {
            return GenericToolResponse::error(
                $filterResult['code'],
                $filterResult['message'],
                $traceId,
                $filterResult['path']
            );
        }

        $maxGroups = $this->config->maxGroups();
        $plan = new AggregatePlanDto(
            entity: $resourceKey,
            operation: $operation,
            field: $field,
            filters: $filterResult['filters'],
            groupBy: $groupBy,
            maxGroups: $maxGroups,
            timezone: $timezone,
            traceId: $traceId,
            context: $context,
        );

        try {
            $result = $entity->executeAggregate($plan);
        } catch (Throwable) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_SOURCE_ERROR,
                'Không thể thực thi thống kê dữ liệu từ nguồn tại thời điểm này.',
                $traceId
            );
        }

        $unit = $result['unit'] ?? ($field !== null ? ($fieldDefs[$field]['unit'] ?? null) : null);
        $matched = (int) ($result['matched'] ?? 0);

        if ($groupBy !== []) {
            $groups = is_array($result['groups'] ?? null) ? array_values($result['groups']) : [];
            if (count($groups) > $maxGroups) {
                return GenericToolResponse::error(
                    GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED,
                    "Số nhóm kết quả vượt quá giới hạn tối đa ({$maxGroups}). Vui lòng thu hẹp bộ lọc thời gian.",
                    $traceId,
                    'group_by'
                );
            }

            $data = ['groups' => $groups];
        } else {
            $data = ['value' => $result['value'] ?? 0];
        }

        $meta = [
            'resource'  => $resourceKey,
            'operation' => $operation,
            'timezone'  => $timezone,
            'matched'   => $matched,
        ];
        if ($unit !== null) {
            $meta['unit'] = $unit;
        }

        return GenericToolResponse::success($data, $meta, $traceId);
    }

    /**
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
     * @return list<string>|false
     */
    protected function normalizeGroupBy(mixed $raw): array|false
    {
        if ($raw === null || $raw === []) {
            return [];
        }

        if (! is_array($raw) || ! array_is_list($raw)) {
            return false;
        }

        $clean = [];
        foreach ($raw as $item) {
            if (! is_string($item) || trim($item) === '') {
                return false;
            }
            $clean[] = trim($item);
        }

        return array_values(array_unique($clean));
    }
}
