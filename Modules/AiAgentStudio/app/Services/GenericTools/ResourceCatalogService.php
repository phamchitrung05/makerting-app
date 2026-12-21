<?php

namespace Modules\AiAgentStudio\Services\GenericTools;

use Modules\AiAgentStudio\Services\StudioUserPermissionChecker;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\QueryableEntityRegistryContract;
use Modules\Core\Contracts\SupportsAggregationContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Dịch vụ danh mục Nguồn dữ liệu (`ResourceCatalogService`)
 * phục vụ `studio.list_resources` và `studio.describe_resource`.
 * =====================================================================
 *
 * Bảo vệ tuyệt đối: chỉ trả metadata các entity nằm trong phạm vi
 * `allowed_query_entities` VÀ user hiện tại có quyền Spatie tương ứng.
 * Khi gọi `describeResource()` với entity bị cấm hoặc không tồn tại, trả
 * cùng mã lỗi công khai `RESOURCE_UNAVAILABLE` (chống dò tên resource).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `AgentExecutionContextContract` + tùy chọn `keyword`, `limit`, `cursor`, `resource`.
 * - OUTPUT: Mảng chuẩn `GenericToolResponse::success(...)` hoặc `error(...)`.
 * =====================================================================
 */
class ResourceCatalogService
{
    public function __construct(
        protected readonly QueryableEntityRegistryContract $registry,
        protected readonly GenericToolConfig $config,
    ) {}

    /**
     * CHỨC NĂNG: Liệt kê các nguồn dữ liệu mà Agent + user hiện tại được phép truy cập.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function listResources(array $args, ?AgentExecutionContextContract $context): array
    {
        $traceId = GenericToolResponse::resolveTraceId($context);
        if ($context === null) {
            return GenericToolResponse::error(GenericToolResponse::ERR_TOOL_FORBIDDEN, 'Thiếu ngữ cảnh thực thi để kiểm quyền nguồn dữ liệu.', $traceId);
        }

        $keyword = mb_strtolower(trim((string) ($args['keyword'] ?? '')), 'UTF-8');
        $limit = isset($args['limit'])
            ? max(1, min($this->config->maxLimit(), (int) $args['limit']))
            : $this->config->defaultLimit();

        $allowedEntities = $this->resolveVisibleEntities($context);
        if ($keyword !== '') {
            $allowedEntities = array_values(array_filter(
                $allowedEntities,
                static fn (QueryableEntityContract $entity): bool => str_contains(mb_strtolower($entity->entity(), 'UTF-8'), $keyword)
                    || str_contains(mb_strtolower($entity->label(), 'UTF-8'), $keyword)
                    || str_contains(mb_strtolower($entity->description(), 'UTF-8'), $keyword)
                    || str_contains(mb_strtolower($entity->module(), 'UTF-8'), $keyword)
            ));
        }

        $slice = array_slice($allowedEntities, 0, $limit);
        $hasMore = count($allowedEntities) > $limit;

        $resources = array_map(fn (QueryableEntityContract $entity): array => [
            'resource'            => strtolower(trim($entity->entity())),
            'module'              => $entity->module(),
            'label'               => $entity->label(),
            'description'         => $entity->description(),
            'operations'          => $this->resolveOperations($entity),
            'supports_typed'      => $entity instanceof SupportsTypedFiltersContract,
            'supports_aggregate'  => $entity instanceof SupportsAggregationContract,
            'max_page_size'       => $entity instanceof SupportsTypedFiltersContract
                ? $this->config->effectiveMaxLimit($entity->maxPageSize())
                : $this->config->legacyMaxLimit(),
        ], $slice);

        return GenericToolResponse::success(
            data: [
                'resources' => $resources,
                'has_more'  => $hasMore,
            ],
            meta: [
                'count'    => count($resources),
                'timezone' => $this->config->defaultTimezone(),
            ],
            traceId: $traceId,
        );
    }

    /**
     * CHỨC NĂNG: Trả schema chi tiết (đã lọc theo quyền) của 1 nguồn dữ liệu cụ thể.
     *
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public function describeResource(array $args, ?AgentExecutionContextContract $context): array
    {
        $traceId = GenericToolResponse::resolveTraceId($context);
        if ($context === null) {
            return GenericToolResponse::error(GenericToolResponse::ERR_TOOL_FORBIDDEN, 'Thiếu ngữ cảnh thực thi để kiểm quyền nguồn dữ liệu.', $traceId);
        }

        $resourceKey = strtolower(trim((string) ($args['resource'] ?? ($args['entity'] ?? ''))));
        if ($resourceKey === '') {
            return GenericToolResponse::error(GenericToolResponse::ERR_INVALID_INPUT, 'Thiếu tham số bắt buộc "resource".', $traceId, 'resource');
        }

        $entity = $this->findAuthorizedEntity($resourceKey, $context);
        if ($entity === null) {
            return GenericToolResponse::error(
                GenericToolResponse::ERR_RESOURCE_UNAVAILABLE,
                "Nguồn dữ liệu '{$resourceKey}' không khả dụng.",
                $traceId,
                'resource'
            );
        }

        $fields = $entity instanceof SupportsTypedFiltersContract
            ? $entity->fieldDefinitions()
            : $this->buildLegacyFieldDefinitions($entity);

        $groupBy = [];
        foreach ($fields as $fieldKey => $def) {
            if (! empty($def['groupable'])) {
                $groupBy[] = $fieldKey;
            }
        }

        return GenericToolResponse::success(
            data: [
                'resource'           => strtolower(trim($entity->entity())),
                'module'             => $entity->module(),
                'label'              => $entity->label(),
                'description'        => $entity->description(),
                'operations'         => $this->resolveOperations($entity),
                'fields'             => $fields,
                'default_fields'     => $entity->defaultFields(),
                'includes'           => $entity->allowedIncludes(),
                'sorts'              => $entity->allowedSorts(),
                'group_by'           => $groupBy,
                'supports_typed'     => $entity instanceof SupportsTypedFiltersContract,
                'supports_aggregate' => $entity instanceof SupportsAggregationContract,
                'max_page_size'      => $entity instanceof SupportsTypedFiltersContract
                    ? $this->config->effectiveMaxLimit($entity->maxPageSize())
                    : $this->config->legacyMaxLimit(),
            ],
            meta: [
                'resource' => strtolower(trim($entity->entity())),
                'timezone' => $this->config->defaultTimezone(),
            ],
            traceId: $traceId,
        );
    }

    /**
     * CHỨC NĂNG: Tìm 1 entity nếu nằm trong danh sách cho phép VÀ user hiện tại đủ quyền Spatie.
     */
    protected function findAuthorizedEntity(string $resourceKey, AgentExecutionContextContract $context): ?QueryableEntityContract
    {
        $allowAny = (bool) $context->variable('allow_any_query_entity', false);
        $allowedKeys = $this->resolveAllowedKeys($context);

        if (! $allowAny && ! in_array($resourceKey, $allowedKeys, true)) {
            return null;
        }

        $entity = $this->registry->get($resourceKey);
        if ($entity === null) {
            return null;
        }

        $permission = $entity->requiredPermission();
        if ($permission !== null && $permission !== '' && ! StudioUserPermissionChecker::allows($permission, $context)) {
            return null;
        }

        return $entity;
    }

    /**
     * @return list<QueryableEntityContract>
     */
    protected function resolveVisibleEntities(AgentExecutionContextContract $context): array
    {
        $allowAny = (bool) $context->variable('allow_any_query_entity', false);
        $allowedKeys = $this->resolveAllowedKeys($context);

        if (! $allowAny && $allowedKeys === []) {
            return [];
        }

        $candidates = $allowAny && $allowedKeys === []
            ? array_values($this->registry->all())
            : $this->registry->resolveMany($allowedKeys);

        $visible = [];
        foreach ($candidates as $entity) {
            $permission = $entity->requiredPermission();
            if ($permission !== null && $permission !== '' && ! StudioUserPermissionChecker::allows($permission, $context)) {
                continue;
            }
            $visible[] = $entity;
        }

        usort($visible, static function (QueryableEntityContract $a, QueryableEntityContract $b): int {
            $modCmp = strcmp($a->module(), $b->module());

            return $modCmp !== 0 ? $modCmp : strcmp($a->entity(), $b->entity());
        });

        return $visible;
    }

    /**
     * @return list<string>
     */
    protected function resolveAllowedKeys(AgentExecutionContextContract $context): array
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
     * @return list<string>
     */
    protected function resolveOperations(QueryableEntityContract $entity): array
    {
        if ($entity instanceof SupportsTypedFiltersContract) {
            return array_values(array_unique($entity->supportedOperations()));
        }

        return ['query'];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function buildLegacyFieldDefinitions(QueryableEntityContract $entity): array
    {
        $sorts = $entity->allowedSorts();
        $defs = [];

        foreach ($entity->allowedFields() as $key => $description) {
            $defs[$key] = [
                'type'          => 'string',
                'selectable'    => true,
                'filter_ops'    => [],
                'sortable'      => in_array($key, $sorts, true),
                'groupable'     => false,
                'aggregate_ops' => [],
                'description'   => (string) $description,
            ];
        }

        return $defs;
    }
}
