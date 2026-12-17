<?php

namespace Modules\CustomerStock\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\CustomerStock\Enums\CustomerStockStatus;
use Modules\CustomerStock\Models\CustomerStock;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tra cứu, lọc phân trang và thống kê KPI Kho ký gửi (`CustomerStock`).
 * =====================================================================
 *
 * Tách riêng toàn bộ truy vấn đọc/lọc khỏi `CustomerStockService` và
 * `CustomerStockController` để giữ tầng Controller mỏng đúng chuẩn kiến trúc.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): danh sách enum trạng thái kho và loại biến động cho UI.
 * - detailRelations(bool $withMovements): quan hệ eager-load chuẩn theo ngữ cảnh.
 * - paginate(array $filters, array $pagination): lọc, sắp xếp và phân trang lô ký gửi.
 * - summaryCounts(?int $customerId, ?int $orderId): thống kê KPI số lô & số lượng tồn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Tham số lọc/phân trang hoặc phạm vi khách hàng/đơn hàng.
 * - OUTPUT: Options enum, paginator `CustomerStock` hoặc mảng KPI tổng hợp.
 * =====================================================================
 */
class CustomerStockLookupService
{
    private const SORTABLE_COLUMNS = [
        'id',
        'order_id',
        'customer_name',
        'initial_qty',
        'delivered_qty',
        'remaining_qty',
        'status',
        'stocked_at',
        'last_dispatched_at',
        'created_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách enum tùy chọn trạng thái kho và loại biến động cho UI.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array{statuses: array, movement_types: array}.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): array
    {
        return [
            'statuses'       => CustomerStockStatus::options(),
            'movement_types' => CustomerStockMovementType::options(),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Danh sách quan hệ eager-load chuẩn khi trả chi tiết hoặc danh sách lô ký gửi.
     * =====================================================================
     *
     * INPUT: bool $withMovements (`true` khi nạp chi tiết kèm lịch sử sổ cái).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function detailRelations(bool $withMovements = false): array
    {
        $relations = ['order'];
        if (class_exists(Customer::class)) {
            $relations[] = 'customer';
        }
        if ($withMovements) {
            $relations[] = 'movements.creator';
        }

        return $relations;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lọc, sắp xếp và phân trang danh sách lô hàng ký gửi cho Admin SPA.
     * =====================================================================
     *
     * Hỗ trợ filter `search`, `status`, `customer_id`, `order_id`, `only_available`
     * và sort theo cột whitelist (bao gồm subquery sort theo `customers.name`).
     *
     * INPUT: array<string, mixed> $filters, array{page?: int, per_page?: int, sort_by?: string, sort_desc?: bool} $pagination.
     * OUTPUT: LengthAwarePaginator<CustomerStock> (đã eager-load `customer` và `order`).
     * SIDE EFFECT: Chỉ đọc DB (`customer_stocks`, `customers`, `orders`).
     * =====================================================================
     */
    public function paginate(array $filters, array $pagination): LengthAwarePaginator
    {
        $perPage = min(max((int) ($pagination['per_page'] ?? config('customerstock.per_page', 15)), 1), 100);
        $page = max((int) ($pagination['page'] ?? 1), 1);
        $requestedSort = (string) ($pagination['sort_by'] ?? 'id');
        $sortColumn = in_array($requestedSort, self::SORTABLE_COLUMNS, true) ? $requestedSort : 'id';
        $sortDir = ! empty($pagination['sort_desc']) ? 'desc' : 'asc';

        $customerId = isset($filters['customer_id']) && $filters['customer_id'] !== ''
            ? (int) $filters['customer_id']
            : null;
        $orderId = isset($filters['order_id']) && $filters['order_id'] !== ''
            ? (int) $filters['order_id']
            : null;
        $onlyAvailable = (bool) ($filters['only_available'] ?? false);

        $query = CustomerStock::query()
            ->with($this->detailRelations(false))
            ->search(isset($filters['search']) ? (string) $filters['search'] : null)
            ->status(isset($filters['status']) ? (string) $filters['status'] : null)
            ->forCustomer($customerId)
            ->forOrder($orderId)
            ->onlyAvailable($onlyAvailable);

        if ($sortColumn === 'customer_name') {
            if (class_exists(Customer::class)) {
                $query->orderBy(
                    Customer::query()
                        ->select('name')
                        ->whereColumn('customers.id', 'customer_stocks.customer_id')
                        ->limit(1),
                    $sortDir,
                );
            } else {
                $query->orderBy('id', $sortDir);
            }
        } else {
            $query->orderBy($sortColumn, $sortDir);
        }

        return $query->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI số lô ký gửi theo trạng thái và tổng số lượng tồn/đã giao.
     * =====================================================================
     *
     * INPUT: ?int $customerId, ?int $orderId (lọc theo phạm vi nếu cần).
     * OUTPUT: array{all: int, in_stock: int, partially_delivered: int, depleted: int, cancelled: int, total_initial_qty: int, total_delivered_qty: int, total_remaining_qty: int}.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summaryCounts(?int $customerId = null, ?int $orderId = null): array
    {
        $row = CustomerStock::query()
            ->forCustomer($customerId)
            ->forOrder($orderId)
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as in_stock_count', [CustomerStockStatus::InStock->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as partial_count', [CustomerStockStatus::PartiallyDelivered->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as depleted_count', [CustomerStockStatus::Depleted->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN initial_qty ELSE 0 END), 0) as sum_initial', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN delivered_qty ELSE 0 END), 0) as sum_delivered', [CustomerStockStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN remaining_qty ELSE 0 END), 0) as sum_remaining', [CustomerStockStatus::Cancelled->value])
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
}
