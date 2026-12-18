<?php

namespace Modules\CustomerStock\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service gom nhóm & phân trang Kho ký gửi theo từng Đơn hàng (`order_id`).
 * =====================================================================
 *
 * Giữ cấu trúc lưu từng `order_item_id` ở bảng `customer_stocks` để xuất/kiểm kê
 * chính xác từng SKU, đồng thời gom hiển thị mỗi đơn ký gửi thành 1 dòng tổng hợp
 * (`group_by=order`) cho màn hình danh sách `CustomerStockList`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - paginateGroupedByOrder(): lọc, sort và phân trang các nhóm đơn ký gửi.
 * - summaryCountsGroupedByOrder(): thống kê KPI số lượng đơn ký gửi theo trạng thái.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bộ lọc tìm kiếm, phân trang và phạm vi khách hàng/đơn hàng.
 * - OUTPUT: Paginator nhóm đơn hàng kèm danh sách lô `CustomerStock` con và KPI.
 * =====================================================================
 */
class CustomerStockOrderGroupService
{
    public function __construct(
        private readonly CustomerStockLookupService $lookupService,
    ) {}

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân trang danh sách Kho ký gửi gom thành 1 dòng cho mỗi Đơn hàng (`order_id`).
     * =====================================================================
     *
     * INPUT: array<string, mixed> $filters, array<string, mixed> $pagination.
     * OUTPUT: array{
     *     paginator: LengthAwarePaginator,
     *     groups: array<int, array{primary: CustomerStock, lots: Collection<int, CustomerStock>, totals: array<string, mixed>}>
     * }.
     * SIDE EFFECT: Chỉ đọc DB (`customer_stocks`, `customers`, `orders`).
     * =====================================================================
     */
    public function paginateGroupedByOrder(array $filters, array $pagination): array
    {
        $perPage = min(max((int) ($pagination['per_page'] ?? config('customerstock.per_page', 15)), 1), 100);
        $page = max((int) ($pagination['page'] ?? 1), 1);
        $requestedSort = (string) ($pagination['sort_by'] ?? 'id');
        $sortDir = ! empty($pagination['sort_desc']) ? 'desc' : 'asc';

        $customerId = isset($filters['customer_id']) && $filters['customer_id'] !== ''
            ? (int) $filters['customer_id']
            : null;
        $orderId = isset($filters['order_id']) && $filters['order_id'] !== ''
            ? (int) $filters['order_id']
            : null;
        $onlyAvailable = (bool) ($filters['only_available'] ?? false);
        $statusFilter = isset($filters['status']) ? trim((string) $filters['status']) : '';
        $stockedFrom = isset($filters['stocked_from']) ? trim((string) $filters['stocked_from']) : '';
        $stockedTo = isset($filters['stocked_to']) ? trim((string) $filters['stocked_to']) : '';

        $baseSub = $this->buildOrderGroupSubquery(
            isset($filters['search']) ? (string) $filters['search'] : null,
            $customerId,
            $orderId,
        );

        $outer = DB::query()->fromSub($baseSub, 'stock_groups');

        if ($onlyAvailable) {
            $outer->where('agg_remaining_qty', '>', 0);
        }
        if ($stockedFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $stockedFrom) === 1) {
            $outer->where('latest_stocked_at', '>=', Carbon::parse($stockedFrom)->startOfDay()->toDateTimeString());
        }
        if ($stockedTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $stockedTo) === 1) {
            $outer->where('latest_stocked_at', '<=', Carbon::parse($stockedTo)->endOfDay()->toDateTimeString());
        }
        $this->applyGroupedStatusFilter($outer, $statusFilter);
        $this->applyGroupedSort($outer, $requestedSort, $sortDir);

        $paginator = $outer->paginate($perPage, ['*'], 'page', $page);
        $groupRows = collect($paginator->items());

        if ($groupRows->isEmpty()) {
            return ['paginator' => $paginator, 'groups' => []];
        }

        $orderIds = $groupRows->pluck('order_id')->filter()->map(fn ($id): int => (int) $id)->values()->all();
        $orphanStockIds = $groupRows->whereNull('order_id')->pluck('first_id')->map(fn ($id): int => (int) $id)->values()->all();

        $lots = CustomerStock::query()
            ->with($this->lookupService->detailRelations(false))
            ->where(function ($q) use ($orderIds, $orphanStockIds): void {
                if ($orderIds !== []) {
                    $q->whereIn('order_id', $orderIds);
                }
                if ($orphanStockIds !== []) {
                    $orderIds !== []
                        ? $q->orWhereIn('id', $orphanStockIds)
                        : $q->whereIn('id', $orphanStockIds);
                }
            })
            ->orderBy('id')
            ->get();

        $lotsByGroupKey = $lots->groupBy(fn (CustomerStock $lot): int => $lot->order_id ? (int) $lot->order_id : -(int) $lot->id);

        $groups = [];
        foreach ($groupRows as $groupRow) {
            $groupKey = (int) $groupRow->group_key;
            /** @var Collection<int, CustomerStock> $groupLots */
            $groupLots = $lotsByGroupKey->get($groupKey, collect())->values();
            if ($groupLots->isEmpty()) {
                continue;
            }

            $groups[] = $this->buildOrderGroupPayload($groupLots);
        }

        return [
            'paginator' => $paginator,
            'groups'    => $groups,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI theo từng Đơn hàng ký gửi (`group_by=order`).
     * =====================================================================
     *
     * INPUT: ?int $customerId, ?int $orderId.
     * OUTPUT: array{all: int, in_stock: int, partially_delivered: int, depleted: int, cancelled: int, total_initial_qty: int, total_delivered_qty: int, total_remaining_qty: int}.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summaryCountsGroupedByOrder(?int $customerId = null, ?int $orderId = null): array
    {
        $baseSub = $this->buildOrderGroupSubquery(null, $customerId, $orderId);

        $row = DB::query()
            ->fromSub($baseSub, 'stock_groups')
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN cancelled_rows < total_rows AND agg_remaining_qty > 0 AND agg_delivered_qty = 0 THEN 1 ELSE 0 END) as in_stock_count')
            ->selectRaw('SUM(CASE WHEN cancelled_rows < total_rows AND agg_remaining_qty > 0 AND agg_delivered_qty > 0 THEN 1 ELSE 0 END) as partial_count')
            ->selectRaw('SUM(CASE WHEN cancelled_rows < total_rows AND agg_remaining_qty <= 0 THEN 1 ELSE 0 END) as depleted_count')
            ->selectRaw('SUM(CASE WHEN cancelled_rows = total_rows THEN 1 ELSE 0 END) as cancelled_count')
            ->selectRaw('COALESCE(SUM(agg_initial_qty), 0) as sum_initial')
            ->selectRaw('COALESCE(SUM(agg_delivered_qty), 0) as sum_delivered')
            ->selectRaw('COALESCE(SUM(agg_remaining_qty), 0) as sum_remaining')
            ->first();

        return [
            'all'                 => (int) ($row->total_all ?? 0),
            'in_stock'            => (int) ($row->in_stock_count ?? 0),
            'partially_delivered' => (int) ($row->partial_count ?? 0),
            'depleted'            => (int) ($row->depleted_count ?? 0),
            'cancelled'           => (int) ($row->cancelled_count ?? 0),
            'total_initial_qty'   => (int) ($row->sum_initial ?? 0),
            'total_delivered_qty' => (int) ($row->sum_delivered ?? 0),
            'total_remaining_qty' => (int) ($row->sum_remaining ?? 0),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Dựng subquery gom `customer_stocks` theo `order_id` dùng chung cho lọc và KPI.
     * =====================================================================
     */
    private function buildOrderGroupSubquery(?string $search, ?int $customerId, ?int $orderId)
    {
        $cancelled = CustomerStockStatus::Cancelled->value;
        $cleanSearch = $search !== null ? trim($search) : '';

        return CustomerStock::query()
            ->when($cleanSearch !== '', function ($q) use ($cleanSearch): void {
                $matchingSub = CustomerStock::query()
                    ->search($cleanSearch)
                    ->selectRaw('COALESCE(order_id, -id)');
                $q->whereRaw('COALESCE(order_id, -id) IN (' . $matchingSub->toSql() . ')', $matchingSub->getBindings());
            })
            ->forCustomer($customerId)
            ->forOrder($orderId)
            ->selectRaw('COALESCE(order_id, -id) as group_key')
            ->selectRaw('MAX(order_id) as order_id')
            ->selectRaw('MAX(id) as latest_id')
            ->selectRaw('MIN(id) as first_id')
            ->selectRaw('MAX(customer_id) as customer_id')
            ->selectRaw('SUM(CASE WHEN status != ? THEN initial_qty ELSE 0 END) as agg_initial_qty', [$cancelled])
            ->selectRaw('SUM(CASE WHEN status != ? THEN delivered_qty ELSE 0 END) as agg_delivered_qty', [$cancelled])
            ->selectRaw('SUM(CASE WHEN status != ? THEN remaining_qty ELSE 0 END) as agg_remaining_qty', [$cancelled])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_rows', [$cancelled])
            ->selectRaw('COUNT(*) as total_rows')
            ->selectRaw('MAX(stocked_at) as latest_stocked_at')
            ->selectRaw('MAX(last_dispatched_at) as latest_dispatched_at')
            ->selectRaw('MAX(created_at) as latest_created_at')
            ->groupByRaw('COALESCE(order_id, -id)');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Áp bộ lọc trạng thái tổng hợp lên tập đơn ký gửi đã gom nhóm.
     * =====================================================================
     */
    private function applyGroupedStatusFilter(QueryBuilder $outer, string $status): void
    {
        if ($status === '' || $status === 'all') {
            return;
        }

        match ($status) {
            CustomerStockStatus::Cancelled->value => $outer->whereColumn('cancelled_rows', '=', 'total_rows'),
            CustomerStockStatus::Depleted->value  => $outer->whereColumn('cancelled_rows', '<', 'total_rows')
                ->where('agg_remaining_qty', '<=', 0),
            CustomerStockStatus::PartiallyDelivered->value => $outer->whereColumn('cancelled_rows', '<', 'total_rows')
                ->where('agg_remaining_qty', '>', 0)
                ->where('agg_delivered_qty', '>', 0),
            CustomerStockStatus::InStock->value => $outer->whereColumn('cancelled_rows', '<', 'total_rows')
                ->where('agg_remaining_qty', '>', 0)
                ->where('agg_delivered_qty', '=', 0),
            default => null,
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Áp thứ tự sắp xếp an toàn theo whitelist trên bảng nhóm `stock_groups`.
     * =====================================================================
     */
    private function applyGroupedSort(QueryBuilder $outer, string $requestedSort, string $sortDir): void
    {
        if ($requestedSort === 'customer_name' && class_exists(Customer::class)) {
            $outer->orderBy(
                Customer::query()
                    ->select('name')
                    ->whereColumn('customers.id', 'stock_groups.customer_id')
                    ->limit(1),
                $sortDir,
            );

            return;
        }

        $column = match ($requestedSort) {
            'order_id'           => 'order_id',
            'initial_qty'        => 'agg_initial_qty',
            'delivered_qty'      => 'agg_delivered_qty',
            'remaining_qty'      => 'agg_remaining_qty',
            'stocked_at'         => 'latest_stocked_at',
            'last_dispatched_at' => 'latest_dispatched_at',
            'created_at'         => 'latest_created_at',
            default              => 'latest_id',
        };

        $outer->orderBy($column, $sortDir);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tổng hợp số lượng & trạng thái đại diện cho danh sách các lô cùng 1 Đơn hàng.
     * =====================================================================
     *
     * INPUT: Collection<int, CustomerStock> $groupLots.
     * OUTPUT: array{primary: CustomerStock, lots: Collection<int, CustomerStock>, totals: array<string, mixed>}.
     * =====================================================================
     */
    private function buildOrderGroupPayload(Collection $groupLots): array
    {
        $activeLots = $groupLots->filter(
            fn (CustomerStock $lot): bool => $lot->statusEnum() !== CustomerStockStatus::Cancelled,
        );

        /** @var CustomerStock $primary */
        $primary = $activeLots->first(fn (CustomerStock $lot): bool => (int) $lot->remaining_qty > 0)
            ?? $activeLots->first()
            ?? $groupLots->first();

        $totalInitial = (int) $activeLots->sum('initial_qty');
        $totalDelivered = (int) $activeLots->sum('delivered_qty');
        $totalRemaining = (int) $activeLots->sum('remaining_qty');

        if ($activeLots->isEmpty()) {
            $statusEnum = CustomerStockStatus::Cancelled;
        } elseif ($totalRemaining <= 0) {
            $statusEnum = CustomerStockStatus::Depleted;
        } elseif ($totalDelivered > 0) {
            $statusEnum = CustomerStockStatus::PartiallyDelivered;
        } else {
            $statusEnum = CustomerStockStatus::InStock;
        }

        $distinctUnits = $groupLots
            ->map(fn (CustomerStock $lot): string => (string) ($lot->unit ?: 'cái'))
            ->unique()
            ->values();

        return [
            'primary' => $primary,
            'lots'    => $groupLots,
            'totals'  => [
                'initial_qty'        => $totalInitial,
                'delivered_qty'      => $totalDelivered,
                'remaining_qty'      => $totalRemaining,
                'dispatched_percent' => $totalInitial > 0 ? min(100, (int) round(($totalDelivered / $totalInitial) * 100)) : 0,
                'unit'               => $distinctUnits->count() === 1 ? (string) $distinctUnits->first() : 'SP',
                'status'             => $statusEnum->value,
                'status_label'       => $statusEnum->label(),
                'status_color'       => $statusEnum->color(),
                'status_icon'        => $statusEnum->icon(),
                'items_count'        => $groupLots->count(),
            ],
        ];
    }
}
