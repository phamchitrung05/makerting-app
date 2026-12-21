<?php

namespace Modules\Order\Ai\Entities;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Core\Contracts\QueryableEntityContract;
use Modules\Core\Contracts\SupportsAggregationContract;
use Modules\Core\Contracts\SupportsTypedFiltersContract;
use Modules\Core\DTOs\AggregatePlanDto;
use Modules\Core\DTOs\QueryEntityRequestDto;
use Modules\Core\DTOs\QueryFilterDto;
use Modules\Core\DTOs\TypedQueryPlanDto;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Khai báo nguồn dữ liệu `order_item` cho Generic Tools
 * (`studio.query_data` & `studio.aggregate_data`) phục vụ thống kê sản
 * phẩm bán chạy theo số lượng (`SUM(quantity)`) hoặc doanh số (`SUM(line_total)`).
 * =====================================================================
 */
class OrderItemQueryEntity implements QueryableEntityContract, SupportsTypedFiltersContract, SupportsAggregationContract
{
    public const ENTITY_KEY = 'order_item';

    public function entity(): string
    {
        return self::ENTITY_KEY;
    }

    public function module(): string
    {
        return 'order';
    }

    public function label(): string
    {
        return 'Chi tiết sản phẩm trong đơn (Order Items)';
    }

    public function description(): string
    {
        return 'Tra cứu và thống kê dòng sản phẩm đã đặt (`SUM(quantity)`, `SUM(line_total)`, `group_by` theo `product_name`/`product_id`) để báo cáo sản phẩm bán chạy theo kỳ.';
    }

    public function requiredPermission(): ?string
    {
        return 'order.view';
    }

    public function allowedFields(): array
    {
        return [
            'id'               => 'ID dòng sản phẩm',
            'order_id'         => 'ID đơn hàng cha',
            'product_id'       => 'ID sản phẩm',
            'product_name'     => 'Tên sản phẩm',
            'sku'              => 'Mã SKU',
            'unit'             => 'Đơn vị tính',
            'quantity'         => 'Số lượng đặt',
            'unit_price'       => 'Đơn giá (VNĐ)',
            'line_total'       => 'Thành tiền dòng (VNĐ)',
            'order_status'     => 'Trạng thái đơn hàng cha',
            'order_created_at' => 'Thời điểm tạo đơn hàng cha',
        ];
    }

    public function defaultFields(): array
    {
        return ['id', 'order_id', 'product_id', 'product_name', 'sku', 'quantity', 'line_total', 'order_status'];
    }

    public function allowedFilters(): array
    {
        return [
            'order_id'     => 'Lọc theo ID đơn hàng',
            'product_id'   => 'Lọc theo ID sản phẩm',
            'sku'          => 'Lọc chính xác theo mã SKU',
            'order_status' => 'Lọc theo trạng thái đơn cha',
        ];
    }

    public function allowedIncludes(): array
    {
        return [];
    }

    public function allowedSorts(): array
    {
        return ['id', 'quantity', 'line_total', 'order_created_at'];
    }

    public function supportedOperations(): array
    {
        return ['query', 'count', 'sum'];
    }

    public function maxPageSize(): ?int
    {
        return 100;
    }

    public function fieldDefinitions(): array
    {
        return [
            'id'               => ['type' => 'integer', 'selectable' => true, 'filter_ops' => ['eq'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => [], 'description' => 'ID dòng sản phẩm'],
            'order_id'         => ['type' => 'integer', 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => [], 'description' => 'ID đơn hàng cha'],
            'product_id'       => ['type' => 'integer', 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => [], 'description' => 'ID sản phẩm'],
            'product_name'     => ['type' => 'string', 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => [], 'description' => 'Tên sản phẩm'],
            'sku'              => ['type' => 'string', 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => [], 'description' => 'Mã SKU'],
            'unit'             => ['type' => 'string', 'selectable' => true, 'filter_ops' => [], 'sortable' => false, 'groupable' => false, 'aggregate_ops' => [], 'description' => 'Đơn vị tính'],
            'quantity'         => ['type' => 'integer', 'selectable' => true, 'filter_ops' => ['gt', 'gte', 'lt'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => ['sum'], 'description' => 'Số lượng đặt'],
            'unit_price'       => ['type' => 'float', 'unit' => 'VND', 'selectable' => true, 'filter_ops' => [], 'sortable' => false, 'groupable' => false, 'aggregate_ops' => [], 'description' => 'Đơn giá (VNĐ)'],
            'line_total'       => ['type' => 'float', 'unit' => 'VND', 'selectable' => true, 'filter_ops' => ['gt', 'gte', 'lt'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => ['sum'], 'description' => 'Thành tiền dòng (VNĐ)'],
            'order_status'     => ['type' => 'string', 'enum' => array_column(OrderStatus::cases(), 'value'), 'selectable' => true, 'filter_ops' => ['eq', 'in'], 'sortable' => false, 'groupable' => true, 'aggregate_ops' => [], 'description' => 'Trạng thái đơn cha'],
            'order_created_at' => ['type' => 'datetime', 'selectable' => true, 'filter_ops' => ['gte', 'lt'], 'sortable' => true, 'groupable' => false, 'aggregate_ops' => [], 'description' => 'Thời điểm tạo đơn cha'],
        ];
    }

    public function executeQuery(QueryEntityRequestDto $request): array
    {
        $query = $this->baseJoinedQuery();
        if ($request->id !== null && $request->id !== '') {
            $query->where('order_items.id', (int) $request->id);
        } elseif ($request->code !== null && trim($request->code) !== '') {
            $query->where('order_items.sku', trim($request->code));
        } else {
            if ($request->keyword !== null && trim($request->keyword) !== '') {
                $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($request->keyword));
                $query->whereRaw("order_items.product_name LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
            }
            foreach (['order_id', 'product_id', 'sku'] as $col) {
                $val = $request->filter($col);
                if ($val !== null && $val !== '') {
                    $query->where("order_items.{$col}", $val);
                }
            }
            if ($status = trim((string) $request->filter('order_status', ''))) {
                $query->where('orders.status', $status);
            }
        }

        return $query->orderByDesc('order_items.id')->limit(max(1, $request->limit))->get()
            ->map(static fn ($row): array => [
                'id'               => (int) $row->id,
                'order_id'         => (int) $row->order_id,
                'product_id'       => $row->product_id !== null ? (int) $row->product_id : null,
                'product_name'     => $row->product_name,
                'sku'              => $row->sku,
                'unit'             => $row->unit,
                'quantity'         => (int) $row->quantity,
                'unit_price'       => (float) $row->unit_price,
                'line_total'       => (float) $row->line_total,
                'order_status'     => $row->order_status,
                'order_created_at' => $row->order_created_at !== null ? CarbonImmutable::parse($row->order_created_at)->toIso8601String() : null,
            ])->values()->all();
    }

    public function executeTypedQuery(TypedQueryPlanDto $plan): array
    {
        $query = $this->baseJoinedQuery();
        if ($plan->keyword !== null && trim($plan->keyword) !== '') {
            $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], trim($plan->keyword));
            $query->whereRaw("order_items.product_name LIKE ? ESCAPE '!'", ["%{$escaped}%"]);
        }
        $this->applyTypedFilters($query, $plan->filters);

        $sorts = $plan->sorts !== [] ? $plan->sorts : [['field' => 'id', 'direction' => 'desc']];
        foreach ($sorts as $sort) {
            $query->orderBy($this->resolveColumn($sort['field']), $sort['direction']);
        }

        return $query->limit($plan->limit + 1)->get()
            ->map(static fn ($row): array => [
                'id'               => (int) $row->id,
                'order_id'         => (int) $row->order_id,
                'product_id'       => $row->product_id !== null ? (int) $row->product_id : null,
                'product_name'     => $row->product_name,
                'sku'              => $row->sku,
                'unit'             => $row->unit,
                'quantity'         => (int) $row->quantity,
                'unit_price'       => (float) $row->unit_price,
                'line_total'       => (float) $row->line_total,
                'order_status'     => $row->order_status,
                'order_created_at' => $row->order_created_at !== null ? CarbonImmutable::parse($row->order_created_at)->toIso8601String() : null,
            ])->values()->all();
    }

    public function executeAggregate(AggregatePlanDto $plan): array
    {
        $baseQuery = $this->baseJoinedQuery();
        $this->applyTypedFilters($baseQuery, $plan->filters);
        $matched = (int) (clone $baseQuery)->count();

        if ($plan->groupBy !== []) {
            $publicCol = $plan->groupBy[0];
            $sqlCol = $this->resolveColumn($publicCol);
            $aggExpr = $plan->operation === AggregatePlanDto::OP_SUM
                ? 'COALESCE(SUM(' . $this->resolveColumn((string) $plan->field) . '), 0) as agg_value'
                : 'COUNT(*) as agg_value';

            $rows = (clone $baseQuery)
                ->selectRaw("{$sqlCol} as grp_key, {$aggExpr}")
                ->groupBy(DB::raw($sqlCol))
                ->orderByDesc('agg_value')
                ->limit($plan->maxGroups + 1)
                ->get();

            $groups = $rows->map(static fn ($row): array => [
                $publicCol => $row->grp_key,
                'value'    => $plan->operation === AggregatePlanDto::OP_SUM
                    ? ($plan->field === 'quantity' ? (int) $row->agg_value : round((float) $row->agg_value, 2))
                    : (int) $row->agg_value,
            ])->values()->all();

            return ['groups' => $groups, 'matched' => $matched];
        }

        $value = $plan->operation === AggregatePlanDto::OP_SUM
            ? ($plan->field === 'quantity'
                ? (int) (clone $baseQuery)->sum($this->resolveColumn((string) $plan->field))
                : round((float) (clone $baseQuery)->sum($this->resolveColumn((string) $plan->field)), 2))
            : $matched;

        return ['value' => $value, 'matched' => $matched];
    }

    protected function baseJoinedQuery(): Builder
    {
        return OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->select([
                'order_items.id',
                'order_items.order_id',
                'order_items.product_id',
                'order_items.product_name',
                'order_items.sku',
                'order_items.unit',
                'order_items.quantity',
                'order_items.unit_price',
                'order_items.line_total',
                'orders.status as order_status',
                'orders.created_at as order_created_at',
            ]);
    }

    /**
     * @param  list<QueryFilterDto>  $filters
     */
    protected function applyTypedFilters(Builder $query, array $filters): void
    {
        $appTz = (string) config('app.timezone', 'Asia/Ho_Chi_Minh');
        foreach ($filters as $filter) {
            $sqlCol = $this->resolveColumn($filter->field);
            $val = $filter->value;
            if ($filter->field === 'order_created_at' && is_string($val)) {
                $val = CarbonImmutable::parse($val)->setTimezone($appTz)->format('Y-m-d H:i:s');
            }
            match ($filter->op) {
                QueryFilterDto::OP_EQ  => $query->where($sqlCol, '=', $val),
                QueryFilterDto::OP_GT  => $query->where($sqlCol, '>', $val),
                QueryFilterDto::OP_GTE => $query->where($sqlCol, '>=', $val),
                QueryFilterDto::OP_LT  => $query->where($sqlCol, '<', $val),
                QueryFilterDto::OP_IN  => $query->whereIn($sqlCol, is_array($val) ? $val : []),
                default                => null,
            };
        }
    }

    protected function resolveColumn(string $publicField): string
    {
        return match ($publicField) {
            'order_status'     => 'orders.status',
            'order_created_at' => 'orders.created_at',
            default            => "order_items.{$publicField}",
        };
    }
}
