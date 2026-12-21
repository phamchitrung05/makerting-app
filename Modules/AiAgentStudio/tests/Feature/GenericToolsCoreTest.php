<?php

namespace Modules\AiAgentStudio\Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Modules\AiAgentStudio\Ai\Tools\AggregateDataTool;
use Modules\AiAgentStudio\Ai\Tools\DescribeResourceTool;
use Modules\AiAgentStudio\Ai\Tools\ListResourcesTool;
use Modules\AiAgentStudio\Ai\Tools\QuerySystemDataTool;
use Modules\AiAgentStudio\DTOs\AgentExecutionContext;
use Modules\AiAgentStudio\Registries\QueryableEntityRegistry;
use Modules\AiAgentStudio\Services\GenericTools\AggregateExecutor;
use Modules\AiAgentStudio\Services\GenericTools\CursorCodec;
use Modules\AiAgentStudio\Services\GenericTools\DateRangeResolver;
use Modules\AiAgentStudio\Services\GenericTools\FilterValidator;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolConfig;
use Modules\AiAgentStudio\Services\GenericTools\GenericToolResponse;
use Modules\AiAgentStudio\Services\GenericTools\ResourceCatalogService;
use Modules\AiAgentStudio\Services\GenericTools\TypedQueryExecutor;
use Modules\AiAgentStudio\Services\Query\StudioDataQueryExecutor;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\SupportsAggregationContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\AggregatePlanDto;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Core\DTOs\QueryFilterDto;
use Modules\Core\DTOs\TypedQueryPlanDto;
use Modules\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Kiểm thử lõi Task 2 (`GenericTools` — `G02..G13`)
 * bằng fixture độc lập theo đúng dữ liệu mẫu trong Spec.
 * =====================================================================
 */
class GenericToolsCoreTest extends TestCase
{
    use RefreshDatabase;

    protected User $viewer;

    protected User $restricted;

    protected QueryableEntityRegistry $registry;

    protected GenericToolConfig $config;

    protected DateRangeResolver $dateResolver;

    protected FilterValidator $filterValidator;

    protected CursorCodec $cursorCodec;

    protected function setUp(): void
    {
        parent::setUp();
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::findOrCreate('demo.orders.view', 'admin');
        Permission::findOrCreate('demo.customers.view', 'admin');

        $this->viewer = User::query()->create([
            'name'     => 'Viewer Full',
            'email'    => 'gt_viewer_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $this->viewer->givePermissionTo(['demo.orders.view', 'demo.customers.view']);

        $this->restricted = User::query()->create([
            'name'     => 'Viewer Limited',
            'email'    => 'gt_limited_' . uniqid() . '@makerting.local',
            'password' => Hash::make('secret12345'),
        ]);
        $this->restricted->givePermissionTo(['demo.customers.view']);

        $this->registry = new QueryableEntityRegistry();
        $this->registry->register($this->makeDemoOrdersEntity());
        $this->registry->register($this->makeDemoCustomersEntity());
        $this->registry->register($this->makeLegacyEntity());

        $this->config = new GenericToolConfig();
        $this->dateResolver = new DateRangeResolver();
        $this->filterValidator = new FilterValidator($this->config, $this->dateResolver);
        $this->cursorCodec = new CursorCodec();
    }

    public function test_list_and_describe_resources_respect_agent_allowlist_and_spatie_permission(): void
    {
        $catalog = new ResourceCatalogService($this->registry, $this->config);
        $listTool = new ListResourcesTool($catalog);
        $describeTool = new DescribeResourceTool($catalog);

        // Agent chỉ được phép xem demo_orders (G02).
        $ctx = new AgentExecutionContext(
            userId: $this->viewer->id,
            variables: ['allowed_query_entities' => ['demo_orders']],
        );

        $listRes = json_decode($listTool->execute([], $ctx), true);
        $this->assertTrue($listRes['ok']);
        $this->assertSame('success', $listRes['status']);
        $this->assertCount(1, $listRes['data']['resources']);
        $this->assertSame('demo_orders', $listRes['data']['resources'][0]['resource']);
        $this->assertNotEmpty($listRes['trace_id']);

        // Cố tình describe demo_customers -> trả RESOURCE_UNAVAILABLE (không lộ tồn tại).
        $denied = json_decode($describeTool->execute(['resource' => 'demo_customers'], $ctx), true);
        $this->assertFalse($denied['ok']);
        $this->assertSame(GenericToolResponse::ERR_RESOURCE_UNAVAILABLE, $denied['error']['code']);

        // User không có quyền demo.orders.view -> list không hiện demo_orders.
        $ctxRestricted = new AgentExecutionContext(
            userId: $this->restricted->id,
            variables: ['allowed_query_entities' => ['demo_orders', 'demo_customers']],
        );
        $listRestricted = json_decode($listTool->execute([], $ctxRestricted), true);
        $keys = array_column($listRestricted['data']['resources'], 'resource');
        $this->assertSame(['demo_customers'], $keys);
    }

    public function test_date_range_resolver_uses_half_open_boundaries(): void
    {
        $range = $this->dateResolver->halfOpenDayRange('2026-12-21', 'Asia/Ho_Chi_Minh');
        $this->assertNotNull($range);
        $this->assertSame('2026-12-21T00:00:00+07:00', $range['start']->toIso8601String());
        $this->assertSame('2026-12-22T00:00:00+07:00', $range['end_exclusive']->toIso8601String());

        $this->assertNull($this->dateResolver->halfOpenDayRange('2026-02-31', 'Asia/Ho_Chi_Minh'));
        $this->assertNull($this->dateResolver->parseDateTime('not-a-date', 'Asia/Ho_Chi_Minh'));
    }

    public function test_filter_validator_rejects_invalid_fields_ops_types_enums_and_limits(): void
    {
        $fieldDefs = $this->makeDemoOrdersEntity()->fieldDefinitions();

        // Trường cấm (G08)
        $resField = $this->filterValidator->validate([
            ['field' => 'internal_note', 'op' => 'eq', 'value' => 'secret'],
        ], $fieldDefs, 'Asia/Ho_Chi_Minh');
        $this->assertFalse($resField['ok']);
        $this->assertSame(GenericToolResponse::ERR_FIELD_FORBIDDEN, $resField['code']);

        // Toán tử lạ (G09)
        $resOp = $this->filterValidator->validate([
            ['field' => 'payment_status', 'op' => 'like', 'value' => 'un%'],
        ], $fieldDefs, 'Asia/Ho_Chi_Minh');
        $this->assertFalse($resOp['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_FILTER, $resOp['code']);
        $this->assertSame('filters.0.op', $resOp['path']);

        // Thuộc tính lạ
        $resExtra = $this->filterValidator->validate([
            ['field' => 'status', 'op' => 'eq', 'value' => 'pending', 'raw_sql' => '1=1'],
        ], $fieldDefs, 'Asia/Ho_Chi_Minh');
        $this->assertFalse($resExtra['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_FILTER, $resExtra['code']);

        // Sai kiểu số nguyên
        $resType = $this->filterValidator->validate([
            ['field' => 'total_amount', 'op' => 'gt', 'value' => '1000000'],
        ], $fieldDefs, 'Asia/Ho_Chi_Minh');
        $this->assertFalse($resType['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_FILTER, $resType['code']);

        // Sai enum
        $resEnum = $this->filterValidator->validate([
            ['field' => 'status', 'op' => 'eq', 'value' => 'unknown_status'],
        ], $fieldDefs, 'Asia/Ho_Chi_Minh');
        $this->assertFalse($resEnum['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_FILTER, $resEnum['code']);

        // Vượt max_filters
        config()->set('aiagentstudio.generic_tools.max_filters', 2);
        $resLimit = $this->filterValidator->validate([
            ['field' => 'status', 'op' => 'eq', 'value' => 'pending'],
            ['field' => 'payment_status', 'op' => 'eq', 'value' => 'unpaid'],
            ['field' => 'total_amount', 'op' => 'gt', 'value' => 100],
        ], $fieldDefs, 'Asia/Ho_Chi_Minh');
        $this->assertFalse($resLimit['ok']);
        $this->assertSame(GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED, $resLimit['code']);
    }

    public function test_query_data_typed_filters_cursor_and_legacy_rejection(): void
    {
        $typedExec = new TypedQueryExecutor($this->filterValidator, $this->cursorCodec, $this->config);
        $executor = new StudioDataQueryExecutor($this->registry, $typedExec);
        $queryTool = new QuerySystemDataTool($executor);

        $ctx = new AgentExecutionContext(
            userId: $this->viewer->id,
            variables: ['allowed_query_entities' => ['demo_orders', 'legacy_only']],
        );

        // G05: unpaid AND total_amount > 1_000_000 -> chỉ lấy đơn 102 (loại 103 đúng ngưỡng & 104 phạm vi B).
        $res = json_decode($queryTool->execute([
            'entity'  => 'demo_orders',
            'fields'  => ['id', 'total_amount', 'payment_status'],
            'filters' => [
                ['field' => 'payment_status', 'op' => 'eq', 'value' => 'unpaid'],
                ['field' => 'total_amount', 'op' => 'gt', 'value' => 1000000],
            ],
            'sorts' => [['field' => 'created_at', 'direction' => 'desc']],
            'limit' => 10,
        ], $ctx), true);

        $this->assertTrue($res['ok']);
        $this->assertSame('success', $res['status']);
        $this->assertCount(1, $res['items']);
        $this->assertSame(102, $res['items'][0]['id']);
        $this->assertFalse($res['has_more']);
        $this->assertNotEmpty($res['trace_id']);

        // G10: Phân trang ổn định limit=1 + cursor và từ chối cursor bị đổi filter.
        $page1 = json_decode($queryTool->execute([
            'entity'  => 'demo_orders',
            'fields'  => ['id', 'created_at'],
            'filters' => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
            ],
            'sorts' => [['field' => 'created_at', 'direction' => 'asc']],
            'limit' => 1,
        ], $ctx), true);
        $this->assertTrue($page1['has_more']);
        $this->assertSame(101, $page1['items'][0]['id']);
        $this->assertNotNull($page1['next_cursor']);

        $page2 = json_decode($queryTool->execute([
            'entity'  => 'demo_orders',
            'fields'  => ['id', 'created_at'],
            'filters' => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
            ],
            'sorts'  => [['field' => 'created_at', 'direction' => 'asc']],
            'limit'  => 1,
            'cursor' => $page1['next_cursor'],
        ], $ctx), true);
        $this->assertFalse($page2['has_more']);
        $this->assertSame(102, $page2['items'][0]['id']);

        $badCursor = json_decode($queryTool->execute([
            'entity'  => 'demo_orders',
            'fields'  => ['id', 'created_at'],
            'filters' => [['field' => 'status', 'op' => 'eq', 'value' => 'pending']],
            'sorts'   => [['field' => 'created_at', 'direction' => 'asc']],
            'limit'   => 1,
            'cursor'  => $page1['next_cursor'],
        ], $ctx), true);
        $this->assertFalse($badCursor['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_CURSOR, $badCursor['error']['code']);

        // Truyền filters có kiểu vào entity cũ chưa hỗ trợ -> INVALID_OPERATION.
        $legacyErr = json_decode($queryTool->execute([
            'entity'  => 'legacy_only',
            'filters' => [['field' => 'name', 'op' => 'eq', 'value' => 'a']],
        ], $ctx), true);
        $this->assertFalse($legacyErr['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_OPERATION, $legacyErr['error']['code']);

        // Trường cấm trong fields -> FIELD_FORBIDDEN.
        $forbiddenField = json_decode($queryTool->execute([
            'entity'  => 'demo_orders',
            'fields'  => ['id', 'internal_note'],
            'filters' => [],
        ], $ctx), true);
        $this->assertFalse($forbiddenField['ok']);
        $this->assertSame(GenericToolResponse::ERR_FIELD_FORBIDDEN, $forbiddenField['error']['code']);
    }

    public function test_aggregate_data_handles_counts_sums_groups_empty_and_permissions(): void
    {
        $aggExec = new AggregateExecutor($this->registry, $this->filterValidator, $this->config);
        $aggTool = new AggregateDataTool($aggExec);

        $ctx = new AgentExecutionContext(
            userId: $this->viewer->id,
            variables: ['allowed_query_entities' => ['demo_orders', 'demo_customers']],
        );

        // G03: Đếm đơn ngày 21/12/2026 theo nhóm status -> completed: 1, pending: 1.
        $countGrouped = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'count',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
            ],
            'group_by' => ['status'],
        ], $ctx), true);

        $this->assertTrue($countGrouped['ok']);
        $this->assertSame(2, $countGrouped['meta']['matched']);
        $this->assertEqualsCanonicalizing([
            ['status' => 'completed', 'value' => 1],
            ['status' => 'pending', 'value' => 1],
        ], $countGrouped['data']['groups']);

        // G04: Tổng giá trị đơn ngày 21/12/2026 -> 1.700.000 VND.
        $sumRes = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'sum',
            'field'     => 'total_amount',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2026-12-21T00:00:00+07:00'],
                ['field' => 'created_at', 'op' => 'lt', 'value' => '2026-12-22T00:00:00+07:00'],
            ],
        ], $ctx), true);

        $this->assertTrue($sumRes['ok']);
        $this->assertSame(1700000, $sumRes['data']['value']);
        $this->assertSame('VND', $sumRes['meta']['unit']);

        // G07: Tập rỗng -> success + 0; thiếu quyền -> TOOL_FORBIDDEN (không trả 0).
        $emptyRes = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'count',
            'filters'   => [
                ['field' => 'created_at', 'op' => 'gte', 'value' => '2030-01-01T00:00:00+07:00'],
            ],
        ], $ctx), true);
        $this->assertTrue($emptyRes['ok']);
        $this->assertSame(0, $emptyRes['data']['value']);
        $this->assertSame(0, $emptyRes['meta']['matched']);

        $ctxNoPerm = new AgentExecutionContext(
            userId: $this->restricted->id,
            variables: ['allowed_query_entities' => ['demo_orders', 'demo_customers']],
        );
        $permDenied = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'count',
        ], $ctxNoPerm), true);
        $this->assertFalse($permDenied['ok']);
        $this->assertSame(GenericToolResponse::ERR_TOOL_FORBIDDEN, $permDenied['error']['code']);

        // G13: Agent chỉ được phép xem demo_customers -> không được aggregate demo_orders.
        $ctxCustomerOnly = new AgentExecutionContext(
            userId: $this->viewer->id,
            variables: ['allowed_query_entities' => ['demo_customers']],
        );
        $scopeDenied = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'count',
        ], $ctxCustomerOnly), true);
        $this->assertFalse($scopeDenied['ok']);
        $this->assertSame(GenericToolResponse::ERR_RESOURCE_UNAVAILABLE, $scopeDenied['error']['code']);

        // count cấm truyền field; sum trên trường không hỗ trợ -> lỗi.
        $badCount = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'count',
            'field'     => 'id',
        ], $ctx), true);
        $this->assertFalse($badCount['ok']);
        $this->assertSame(GenericToolResponse::ERR_INVALID_INPUT, $badCount['error']['code']);

        $badSum = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'sum',
            'field'     => 'id',
        ], $ctx), true);
        $this->assertFalse($badSum['ok']);
        $this->assertSame(GenericToolResponse::ERR_FIELD_FORBIDDEN, $badSum['error']['code']);

        // G12: Vượt max_groups -> QUERY_LIMIT_EXCEEDED.
        config()->set('aiagentstudio.generic_tools.max_groups', 1);
        $tooManyGroups = json_decode($aggTool->execute([
            'resource'  => 'demo_orders',
            'operation' => 'count',
            'group_by'  => ['status'],
        ], $ctx), true);
        $this->assertFalse($tooManyGroups['ok']);
        $this->assertSame(GenericToolResponse::ERR_QUERY_LIMIT_EXCEEDED, $tooManyGroups['error']['code']);
    }

    private function makeDemoOrdersEntity(): QueryableEntityContract
    {
        return new class implements QueryableEntityContract, SupportsTypedFiltersContract, SupportsAggregationContract
        {
            /** @var list<array<string, mixed>> */
            private array $rows = [
                ['id' => 101, 'scope' => 'A', 'created_at' => '2026-12-21T00:00:00+07:00', 'status' => 'completed', 'payment_status' => 'paid', 'total_amount' => 500000],
                ['id' => 102, 'scope' => 'A', 'created_at' => '2026-12-21T23:59:00+07:00', 'status' => 'pending', 'payment_status' => 'unpaid', 'total_amount' => 1200000],
                ['id' => 103, 'scope' => 'A', 'created_at' => '2026-12-22T00:00:00+07:00', 'status' => 'pending', 'payment_status' => 'unpaid', 'total_amount' => 1000000],
                ['id' => 104, 'scope' => 'B', 'created_at' => '2026-12-21T12:00:00+07:00', 'status' => 'completed', 'payment_status' => 'unpaid', 'total_amount' => 9000000],
            ];

            public function entity(): string { return 'demo_orders'; }
            public function module(): string { return 'order'; }
            public function label(): string { return 'Đơn hàng mẫu'; }
            public function description(): string { return 'Fixture đơn hàng'; }
            public function requiredPermission(): ?string { return 'demo.orders.view'; }
            public function allowedFields(): array { return ['id' => 'ID', 'created_at' => 'Created', 'status' => 'Status', 'payment_status' => 'Payment', 'total_amount' => 'Total']; }
            public function defaultFields(): array { return ['id', 'status', 'total_amount']; }
            public function allowedFilters(): array { return ['status' => 'Status']; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return ['id', 'created_at', 'total_amount']; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
            public function supportedOperations(): array { return ['query', 'count', 'sum']; }
            public function maxPageSize(): ?int { return 50; }

            public function fieldDefinitions(): array
            {
                return [
                    'id'             => ['type' => 'integer', 'selectable' => true, 'filter_ops' => ['eq'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => []],
                    'created_at'     => ['type' => 'datetime', 'selectable' => true, 'filter_ops' => ['gte', 'lt'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => []],
                    'status'         => ['type' => 'string', 'enum' => ['pending', 'completed'], 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => []],
                    'payment_status' => ['type' => 'string', 'enum' => ['paid', 'unpaid'], 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => []],
                    'total_amount'   => ['type' => 'integer', 'unit' => 'VND', 'selectable' => true, 'filter_ops' => ['gt', 'gte', 'lt'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => ['sum']],
                ];
            }

            public function executeTypedQuery(TypedQueryPlanDto $plan): array
            {
                $filtered = $this->applyFilters($plan->filters);
                usort($filtered, static function (array $a, array $b) use ($plan): int {
                    foreach ($plan->sorts as $sort) {
                        $cmp = $a[$sort['field']] <=> $b[$sort['field']];
                        if ($cmp !== 0) {
                            return $sort['direction'] === 'desc' ? -$cmp : $cmp;
                        }
                    }

                    return $a['id'] <=> $b['id'];
                });

                if ($plan->cursorValues !== null && isset($plan->cursorValues['id'])) {
                    $cursorId = (int) $plan->cursorValues['id'];
                    $idx = null;
                    foreach ($filtered as $i => $row) {
                        if ($row['id'] === $cursorId) {
                            $idx = $i;
                            break;
                        }
                    }
                    $filtered = $idx !== null ? array_slice($filtered, $idx + 1) : [];
                }

                return array_slice($filtered, 0, $plan->limit + 1);
            }

            public function executeAggregate(AggregatePlanDto $plan): array
            {
                $filtered = $this->applyFilters($plan->filters);
                $matched = count($filtered);

                if ($plan->groupBy !== []) {
                    $col = $plan->groupBy[0];
                    $buckets = [];
                    foreach ($filtered as $row) {
                        $key = $row[$col];
                        $buckets[$key] = ($buckets[$key] ?? 0) + ($plan->operation === 'sum' ? $row[$plan->field] : 1);
                    }
                    $groups = [];
                    foreach ($buckets as $k => $v) {
                        $groups[] = [$col => $k, 'value' => $v];
                    }

                    return ['groups' => $groups, 'matched' => $matched];
                }

                $val = $plan->operation === 'sum'
                    ? array_sum(array_column($filtered, (string) $plan->field))
                    : $matched;

                return ['value' => $val, 'matched' => $matched];
            }

            /**
             * @param  list<QueryFilterDto>  $filters
             * @return list<array<string, mixed>>
             */
            private function applyFilters(array $filters): array
            {
                // Mô phỏng phạm vi A được khóa ở module trước khi áp filter caller.
                $out = array_values(array_filter($this->rows, static fn (array $r): bool => $r['scope'] === 'A'));
                foreach ($filters as $filter) {
                    $out = array_values(array_filter($out, static function (array $row) use ($filter): bool {
                        $v = $row[$filter->field];
                        if ($filter->field === 'created_at') {
                            $v = CarbonImmutable::parse($v)->getTimestamp();
                            $target = CarbonImmutable::parse((string) $filter->value)->getTimestamp();
                        } else {
                            $target = $filter->value;
                        }

                        return match ($filter->op) {
                            'eq'    => $v === $target,
                            'gt'    => $v > $target,
                            'gte'   => $v >= $target,
                            'lt'    => $v < $target,
                            'in'    => is_array($target) && in_array($v, $target, true),
                            default => false,
                        };
                    }));
                }

                return $out;
            }
        };
    }

    private function makeDemoCustomersEntity(): QueryableEntityContract
    {
        return new class implements QueryableEntityContract
        {
            public function entity(): string { return 'demo_customers'; }
            public function module(): string { return 'customer'; }
            public function label(): string { return 'Khách hàng mẫu'; }
            public function description(): string { return 'Fixture khách hàng'; }
            public function requiredPermission(): ?string { return 'demo.customers.view'; }
            public function allowedFields(): array { return ['id' => 'ID']; }
            public function defaultFields(): array { return ['id']; }
            public function allowedFilters(): array { return []; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return ['id']; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
        };
    }

    private function makeLegacyEntity(): QueryableEntityContract
    {
        return new class implements QueryableEntityContract
        {
            public function entity(): string { return 'legacy_only'; }
            public function module(): string { return 'demo'; }
            public function label(): string { return 'Legacy Entity'; }
            public function description(): string { return 'Entity cũ'; }
            public function requiredPermission(): ?string { return null; }
            public function allowedFields(): array { return ['name' => 'Tên']; }
            public function defaultFields(): array { return ['name']; }
            public function allowedFilters(): array { return []; }
            public function allowedIncludes(): array { return []; }
            public function allowedSorts(): array { return []; }
            public function executeQuery(QueryEntityRequestDto $request): array { return []; }
        };
    }
}
