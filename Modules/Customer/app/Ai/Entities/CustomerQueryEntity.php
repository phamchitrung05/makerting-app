<?php

namespace Modules\Customer\Ai\Entities;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Core\Contracts\CustomerFuzzyMatcherContract;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\SupportsAggregationContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\AggregatePlanDto;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Core\DTOs\QueryFilterDto;
use Modules\Core\DTOs\TypedQueryPlanDto;
use Modules\Customer\Contracts\CustomerOrderSummaryContract;
use Modules\Customer\Models\Customer;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu đọc `customer` cho Universal
 * Data Query Tool (`studio.query_data`).
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - entity() / module() / label() / description() / requiredPermission(): metadata & quyền `customer.view`.
 * - allowedFields() / defaultFields() / allowedFilters() / allowedIncludes() / allowedSorts(): khai báo schema đọc.
 * - executeQuery(QueryEntityRequestDto): thực thi lọc khách hàng theo ID, SĐT, từ khóa, trạng thái.
 * - applySort() / mapRow(): sắp xếp và ánh xạ bản ghi `Customer` sang mảng trường cho phép.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `QueryEntityRequestDto` từ `StudioDataQueryExecutor`.
 * - OUTPUT: Danh sách hồ sơ khách hàng sạch `list<array<string, mixed>>`.
 * =====================================================================
 */
class CustomerQueryEntity implements QueryableEntityContract, SupportsTypedFiltersContract, SupportsAggregationContract
{
    public const ENTITY_KEY = 'customer';

    /** CHỨC NĂNG: Trả khóa entity 'customer'. INPUT: không. OUTPUT: string. */
    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    /** CHỨC NĂNG: Trả slug module sở hữu 'customer'. INPUT: không. OUTPUT: string. */
    public function module(): string
    {
        return 'customer';
    }

    /** CHỨC NĂNG: Trả nhãn hiển thị tiếng Việt. INPUT: không. OUTPUT: string. */
    public function label(): string
    {
        return 'Khách hàng (CRM)';
    }

    /** CHỨC NĂNG: Trả mô tả ngắn phạm vi tra cứu hồ sơ khách hàng. INPUT: không. OUTPUT: string. */
    public function description(): string
    {
        return 'Tra cứu hồ sơ khách hàng theo tên, thương hiệu/tên quán, số điện thoại, địa chỉ, ghi chú và thời điểm đặt đơn gần nhất.';
    }

    /** CHỨC NĂNG: Trả quyền Spatie bắt buộc (`customer.view`). INPUT: không. OUTPUT: ?string. */
    public function requiredPermission(): ?string
    {
        return 'customer.view';
    }

    /**
     * CHỨC NĂNG: Khai báo các trường khách hàng được phép đọc.
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFields(): array
    {
        return [
            'id'         => 'ID khách hàng',
            'name'       => 'Tên khách hàng / Người liên hệ',
            'brand_name' => 'Thương hiệu / Tên quán',
            'phone'      => 'Số điện thoại liên hệ',
            'address'    => 'Địa chỉ giao nhận mặc định',
            'note'       => 'Ghi chú hồ sơ khách hàng',
            'is_active'    => 'Trạng thái đang hoạt động',
            'orders_count' => 'Tổng số đơn hàng của khách',
            'last_order'   => 'Thời điểm đặt đơn gần nhất (ISO 8601)',
            'created_at'   => 'Ngày tạo hồ sơ khách',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo bộ trường mặc định khi AI không truyền `fields`.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function defaultFields(): array
    {
        return [
            'id',
            'name',
            'brand_name',
            'phone',
            'address',
            'is_active',
            'last_order',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các khóa bộ lọc hợp lệ (`phone`, `is_active`).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedFilters(): array
    {
        return [
            'phone'     => 'Lọc theo số điện thoại (khớp chứa)',
            'is_active' => 'Lọc trạng thái hoạt động: true (mặc định) hoặc false hoặc all',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo các quan hệ `includes` hỗ trợ (hiện rỗng).
     * INPUT: không. OUTPUT: array<string, string>.
     *
     * @return array<string, string>
     */
    public function allowedIncludes(): array
    {
        return [
            'orders' => 'Danh sách đơn hàng gần đây của khách (mã đơn, trạng thái, thanh toán, tổng tiền, ngày tạo)',
        ];
    }

    /**
     * CHỨC NĂNG: Khai báo danh sách cột được phép sắp xếp.
     * INPUT: không. OUTPUT: list<string>.
     *
     * @return list<string>
     */
    public function allowedSorts(): array
    {
        return ['id', 'name', 'brand_name', 'last_order', 'created_at'];
    }

    /** @return list<string> */
    public function supportedOperations(): array
    {
        return ['query', 'count'];
    }

    public function maxPageSize(): ?int
    {
        return 100;
    }

    /**
     * CHỨC NĂNG: Khai báo schema chi tiết từng trường hỗ trợ lọc `created_at` (`gte/lt`) & `last_order` (`gte/lt`).
     *
     * @return array<string, array<string, mixed>>
     */
    public function fieldDefinitions(): array
    {
        $defs = [];
        foreach ($this->allowedFields() as $key => $desc) {
            $defs[$key] = ['type' => 'string', 'selectable' => true, 'filter_ops' => [], 'sortable' => false, 'groupable' => false, 'aggregate_ops' => [], 'description' => $desc];
        }

        $defs['id']           = array_merge($defs['id'], ['type' => 'integer', 'filter_ops' => ['eq', 'in'], 'sortable' => true]);
        $defs['name']         = array_merge($defs['name'], ['sortable' => true]);
        $defs['brand_name']   = array_merge($defs['brand_name'], ['nullable' => true, 'sortable' => true]);
        $defs['phone']        = array_merge($defs['phone'], ['filter_ops' => ['eq']]);
        $defs['is_active']    = array_merge($defs['is_active'], ['type' => 'boolean', 'filter_ops' => ['eq'], 'groupable' => true]);
        $defs['orders_count'] = array_merge($defs['orders_count'], ['type' => 'integer']);
        $defs['last_order']   = array_merge($defs['last_order'], ['type' => 'datetime', 'nullable' => true, 'filter_ops' => ['gte', 'lt'], 'sortable' => true]);
        $defs['created_at']   = array_merge($defs['created_at'], ['type' => 'datetime', 'filter_ops' => ['gte', 'lt'], 'sortable' => true]);

        return $defs;
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn khách hàng có kiểu (`created_at`, `last_order`, `is_active`, cursor).
     *
     * @return list<array<string, mixed>>
     */
    public function executeTypedQuery(TypedQueryPlanDto $plan): array
    {
        $query = Customer::query();
        $orderSummary = app()->bound(CustomerOrderSummaryContract::class)
            ? app(CustomerOrderSummaryContract::class)
            : null;
        if ($orderSummary !== null && in_array('orders_count', $plan->fields, true)) {
            $orderSummary->applyListMetrics($query);
        }

        if ($plan->keyword !== null && trim($plan->keyword) !== '') {
            $query->search($plan->keyword);
        }
        $this->applyTypedFilters($query, $plan->filters);

        $sorts = $plan->sorts !== [] ? $plan->sorts : [['field' => 'id', 'direction' => 'desc']];
        if ($plan->cursorValues !== null && isset($plan->cursorValues['id'])) {
            $primary = $sorts[0];
            $op = $primary['direction'] === 'desc' ? '<' : '>';
            $cursorId = (int) $plan->cursorValues['id'];
            if ($primary['field'] === 'id') {
                $query->where('id', $op, $cursorId);
            } elseif (array_key_exists($primary['field'], $plan->cursorValues)) {
                $val = $plan->cursorValues[$primary['field']];
                if (in_array($primary['field'], ['created_at', 'last_order'], true) && is_string($val)) {
                    $val = CarbonImmutable::parse($val)->setTimezone((string) config('app.timezone', 'Asia/Ho_Chi_Minh'))->format('Y-m-d H:i:s');
                }
                $field = $primary['field'];
                $query->where(static function (Builder $sub) use ($field, $op, $val, $cursorId): void {
                    $sub->where($field, $op, $val)
                        ->orWhere(static fn (Builder $tie) => $tie->where($field, '=', $val)->where('id', $op, $cursorId));
                });
            }
        }

        foreach ($sorts as $sort) {
            $query->orderBy($sort['field'], $sort['direction']);
        }
        if (! in_array('id', array_column($sorts, 'field'), true)) {
            $query->orderBy('id', $sorts[count($sorts) - 1]['direction']);
        }

        $customers = $query->limit($plan->limit + 1)->get();
        $fuzzyMetaById = [];

        // Fallback khớp mờ tiếng Việt (viết liền/không dấu/lỗi chính tả, vd "BAPHOUSE" -> "BẮP HOUSE - FB HƯƠNG GIANG")
        // khi SQL LIKE trả về 0 kết quả và không đang phân trang cursor.
        if (
            $customers->isEmpty()
            && $plan->cursorValues === null
            && $plan->keyword !== null
            && trim($plan->keyword) !== ''
            && app()->bound(CustomerFuzzyMatcherContract::class)
        ) {
            [$customers, $fuzzyMetaById] = $this->resolveFuzzyFallbackCustomers(
                keyword: $plan->keyword,
                limit: $plan->limit,
                activeOnly: $this->extractActiveFilterFromTypedFilters($plan->filters),
                includeOrderMetrics: $orderSummary !== null && in_array('orders_count', $plan->fields, true),
                orderSummary: $orderSummary,
                applyExtraFilters: fn (Builder $q) => $this->applyTypedFilters($q, $plan->filters),
            );
        }

        $request = new QueryEntityRequestDto(
            entity: $plan->entity,
            fields: $plan->fields,
            includes: $plan->includes,
            limit: $plan->limit + 1,
            context: $plan->context,
        );
        $ordersByCustomer = ($orderSummary !== null && $request->hasInclude('orders'))
            ? $orderSummary->recentOrdersByCustomers($customers->pluck('id')->all(), 20)
            : [];

        return $customers
            ->map(fn (Customer $customer): array => $this->mapRow(
                $customer,
                $request,
                $ordersByCustomer[(int) $customer->id] ?? [],
                $fuzzyMetaById[(int) $customer->id] ?? null,
            ))
            ->values()->all();
    }

    /**
     * CHỨC NĂNG: Thực thi đếm khách hàng (`count`, hỗ trợ `group_by is_active`).
     *
     * @return array<string, mixed>
     */
    public function executeAggregate(AggregatePlanDto $plan): array
    {
        $baseQuery = Customer::query();
        $this->applyTypedFilters($baseQuery, $plan->filters);
        $matched = (int) (clone $baseQuery)->count();

        if ($plan->groupBy !== []) {
            $col = $plan->groupBy[0];
            $rows = (clone $baseQuery)->selectRaw("{$col}, COUNT(*) as agg_value")->groupBy($col)->limit($plan->maxGroups + 1)->get();
            $groups = $rows->map(static fn ($row): array => [
                $col    => $col === 'is_active' ? (bool) $row->{$col} : $row->{$col},
                'value' => (int) $row->agg_value,
            ])->values()->all();

            return ['groups' => $groups, 'matched' => $matched];
        }

        return ['value' => $matched, 'matched' => $matched];
    }

    /**
     * @param  list<QueryFilterDto>  $filters
     */
    protected function applyTypedFilters(Builder $query, array $filters): void
    {
        $appTz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
        foreach ($filters as $filter) {
            $col = $filter->field;
            $val = $filter->value;
            if (in_array($col, ['created_at', 'last_order'], true) && is_string($val)) {
                $val = CarbonImmutable::parse($val)->setTimezone($appTz)->format('Y-m-d H:i:s');
            }
            match ($filter->op) {
                QueryFilterDto::OP_EQ  => $query->where($col, '=', $val),
                QueryFilterDto::OP_GT  => $query->where($col, '>', $val),
                QueryFilterDto::OP_GTE => $query->where($col, '>=', $val),
                QueryFilterDto::OP_LT  => $query->where($col, '<', $val),
                QueryFilterDto::OP_IN  => $query->whereIn($col, is_array($val) ? $val : []),
                default                => null,
            };
        }
    }

    /**
     * CHỨC NĂNG: Thực thi truy vấn danh sách hoặc chi tiết khách hàng theo tham số đã lọc whitelist.
     * INPUT: QueryEntityRequestDto $request. OUTPUT: list<array<string, mixed>>.
     *
     * @return list<array<string, mixed>>
     */
    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = Customer::query();
        $orderSummary = app()->bound(CustomerOrderSummaryContract::class)
            ? app(CustomerOrderSummaryContract::class)
            : null;

        if ($orderSummary !== null && in_array('orders_count', $request->fields, true)) {
            $orderSummary->applyListMetrics($query);
        }

        $activeFilter = $request->filter('is_active', true);
        if ($activeFilter !== 'all' && $activeFilter !== null) {
            $parsedActive = filter_var($activeFilter, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsedActive !== null) {
                $query->active($parsedActive);
            }
        }

        if ($request->id !== null && $request->id !== '') {
            $query->whereKey((int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('phone', trim($request->code));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $query->search($request->keyword);
            }

            if ($phone = trim((string) $request->filter('phone', ''))) {
                $escapedPhone = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $phone);
                $query->whereRaw("phone LIKE ? ESCAPE '!'", ["%{$escapedPhone}%"]);
            }
        }

        $this->applySort($query, $request->sort);

        $customers = $query
            ->limit(max(1, $request->limit))
            ->get();

        $fuzzyMetaById = [];
        if (
            $customers->isEmpty()
            && $request->id === null
            && ($request->code === null || trim($request->code) === '')
            && $request->keyword !== null
            && trim($request->keyword) !== ''
            && app()->bound(CustomerFuzzyMatcherContract::class)
        ) {
            $activeOnly = ($activeFilter !== 'all' && $activeFilter !== null)
                ? filter_var($activeFilter, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
                : null;
            [$customers, $fuzzyMetaById] = $this->resolveFuzzyFallbackCustomers(
                keyword: $request->keyword,
                limit: max(1, $request->limit),
                activeOnly: $activeOnly,
                includeOrderMetrics: $orderSummary !== null && in_array('orders_count', $request->fields, true),
                orderSummary: $orderSummary,
            );
        }

        $ordersByCustomer = ($orderSummary !== null && $request->hasInclude('orders'))
            ? $orderSummary->recentOrdersByCustomers($customers->pluck('id')->all(), 20)
            : [];

        return $customers
            ->map(fn (Customer $customer): array => $this->mapRow(
                $customer,
                $request,
                $ordersByCustomer[(int) $customer->id] ?? [],
                $fuzzyMetaById[(int) $customer->id] ?? null,
            ))
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Fallback khớp mờ tiếng Việt khi SQL LIKE không tìm thấy khách hàng.
     *
     * @param  ?callable(Builder): void  $applyExtraFilters
     * @return array{0: \Illuminate\Database\Eloquent\Collection<int, Customer>, 1: array<int, array{match_score: int, match_reason: string}>}
     */
    protected function resolveFuzzyFallbackCustomers(
        string $keyword,
        int $limit,
        ?bool $activeOnly,
        bool $includeOrderMetrics,
        ?CustomerOrderSummaryContract $orderSummary,
        ?callable $applyExtraFilters = null,
    ): array {
        $matches = app(CustomerFuzzyMatcherContract::class)->findBestMatches(
            keyword: $keyword,
            limit: max(1, min($limit, 10)),
            minScore: 0.58,
            activeOnly: $activeOnly,
        );

        if ($matches === []) {
            return [new \Illuminate\Database\Eloquent\Collection(), []];
        }

        $orderedIds = array_column($matches, 'customer_id');
        $metaById = [];
        foreach ($matches as $m) {
            $metaById[(int) $m['customer_id']] = [
                'match_score'  => (int) $m['score_percent'],
                'match_reason' => (string) $m['match_reason'],
            ];
        }

        $q = Customer::query()->whereIn('id', $orderedIds);
        if ($includeOrderMetrics && $orderSummary !== null) {
            $orderSummary->applyListMetrics($q);
        }
        if ($applyExtraFilters !== null) {
            $applyExtraFilters($q);
        }

        $byId = $q->get()->keyBy('id');
        $sorted = new \Illuminate\Database\Eloquent\Collection();
        foreach ($orderedIds as $cid) {
            if ($byId->has($cid)) {
                $sorted->push($byId->get($cid));
            }
        }

        return [$sorted, $metaById];
    }

    /**
     * @param  list<QueryFilterDto>  $filters
     */
    protected function extractActiveFilterFromTypedFilters(array $filters): ?bool
    {
        foreach ($filters as $filter) {
            if ($filter->field === 'is_active' && $filter->op === QueryFilterDto::OP_EQ) {
                return (bool) $filter->value;
            }
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Áp dụng thứ tự sắp xếp hợp lệ lên query builder (mặc định `id DESC`).
     * INPUT: Builder $query, ?string $sort. OUTPUT: void.
     */
    protected function applySort(Builder $query, ?string $sort): void
    {
        if ($sort === null || trim($sort) === '') {
            $query->latest('id');

            return;
        }

        $desc = str_starts_with($sort, '-');
        $col = ltrim($sort, '-');
        $query->orderBy($col, $desc ? 'desc' : 'asc');
    }

    /**
     * CHỨC NĂNG: Ánh xạ bản ghi `Customer` sang mảng kết quả chỉ gồm các cột trong `$request->fields`.
     * INPUT: Customer $customer, QueryEntityRequestDto $request, list<array<string, mixed>> $recentOrders, ?array $fuzzyMeta.
     * OUTPUT: array<string, mixed>.
     *
     * @param  list<array<string, mixed>>  $recentOrders
     * @param  ?array{match_score: int, match_reason: string}  $fuzzyMeta
     * @return array<string, mixed>
     */
    protected function mapRow(
        Customer $customer,
        QueryEntityRequestDto $request,
        array $recentOrders = [],
        ?array $fuzzyMeta = null,
    ): array {
        $fields = array_flip($request->fields);
        $all = [
            'id'           => (int) $customer->id,
            'name'         => $customer->name,
            'brand_name'   => $customer->brand_name,
            'phone'        => $customer->phone,
            'address'      => $customer->address,
            'note'         => $customer->note,
            'is_active'    => (bool) $customer->is_active,
            'orders_count' => isset($customer->orders_count) ? (int) $customer->orders_count : 0,
            'last_order'   => $customer->last_order?->toIso8601String(),
            'created_at'   => $customer->created_at?->toIso8601String(),
        ];

        $row = [];
        foreach ($all as $key => $val) {
            if (isset($fields[$key])) {
                $row[$key] = $val;
            }
        }

        if ($request->hasInclude('orders')) {
            $row['orders'] = $recentOrders;
        }

        if ($fuzzyMeta !== null) {
            $row['_fuzzy_match_score'] = $fuzzyMeta['match_score'];
            $row['_fuzzy_match_reason'] = $fuzzyMeta['match_reason'];
        }

        return $row;
    }
}
