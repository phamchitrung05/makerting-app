<?php

namespace Modules\Shipping\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;
use Modules\Customer\Models\Customer;
use Modules\CustomerStock\Models\CustomerStock;
use Modules\CustomerStock\Services\CustomerStockService;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Models\Order;
use Modules\Shipping\Enums\ShipmentStatus;
use Modules\Shipping\Enums\ShipmentType;
use Modules\Shipping\Enums\ShippingMethod;
use Modules\Shipping\Models\Shipment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service truy vấn, lọc danh sách, KPI và nạp ngữ cảnh cho `Shipping`.
 * =====================================================================
 *
 * Tách toàn bộ truy vấn đọc, lookup khách hàng/đơn hàng/lô ký gửi (`CustomerStock`),
 * phân trang danh sách và thống kê KPI ra khỏi `ShippingController` và `ShippingService`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / detailRelations().
 * - paginate() / summaryCounts() / findDetail().
 * - lookupCustomers() / lookupOrders() / lookupContext().
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bộ lọc, từ khóa tìm kiếm và ID ngữ cảnh từ `ShippingController` / `ShippingService`.
 * - OUTPUT: Cấu hình tùy chọn, paginator, chi tiết `Shipment` hoặc payload ngữ cảnh tạo phiếu.
 * =====================================================================
 */
class ShippingLookupService
{
    public const SORTABLE_COLUMNS = [
        'id',
        'shipment_code',
        'customer_name',
        'shipping_fee',
        'status',
        'expected_at',
        'dispatched_at',
        'delivered_at',
        'created_at',
    ];

    private readonly ShippingDirectoryService $directoryService;

    public function __construct(
        private readonly CustomerStockService $customerStockService,
        ?ShippingDirectoryService $directoryService = null,
    ) {
        $this->directoryService = $directoryService ?? new ShippingDirectoryService();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình tùy chọn dropdown cho giao diện `Shipping`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): array
    {
        $methods = $this->directoryService->methodOptions(true);

        return [
            'shipment_types'        => ShipmentType::toOptions(),
            'statuses'              => ShipmentStatus::toOptions(),
            'shipping_methods'      => $methods !== [] ? $methods : ShippingMethod::toOptions(),
            'shipping_method_groups' => ShippingMethod::toOptions(),
            'shipping_drivers'      => $this->directoryService->driverOptions(true),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách phiếu giao có phân trang, bộ lọc và sắp xếp.
     * =====================================================================
     *
     * INPUT: array $filters, int $perPage, string $sortBy, string $sortDesc.
     * OUTPUT: LengthAwarePaginator.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function paginate(
        array $filters,
        int $perPage = 15,
        string $sortBy = 'id',
        string $sortDesc = 'desc',
    ): LengthAwarePaginator {
        $safeSortBy = in_array($sortBy, self::SORTABLE_COLUMNS, true) ? $sortBy : 'id';
        $dir = strtolower($sortDesc) === 'asc' ? 'asc' : 'desc';

        $createdFrom = isset($filters['created_from']) ? trim((string) $filters['created_from']) : '';
        $createdTo = isset($filters['created_to']) ? trim((string) $filters['created_to']) : '';

        $query = Shipment::query()
            ->with($this->detailRelations(false))
            ->search($filters['q'] ?? null)
            ->status($filters['status'] ?? null)
            ->shipmentType($filters['shipment_type'] ?? null)
            ->shippingMethod($filters['shipping_method'] ?? null)
            ->forCustomer(isset($filters['customer_id']) ? (int) $filters['customer_id'] : null)
            ->forOrder(isset($filters['order_id']) ? (int) $filters['order_id'] : null)
            ->forCustomerStock(isset($filters['customer_stock_id']) ? (int) $filters['customer_stock_id'] : null);

        if ($createdFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdFrom) === 1) {
            $query->whereDate('created_at', '>=', $createdFrom);
        }
        if ($createdTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $createdTo) === 1) {
            $query->whereDate('created_at', '<=', $createdTo);
        }

        if ($safeSortBy === 'customer_name') {
            $query->orderBy(
                Customer::query()->select('name')->whereColumn('customers.id', 'shipments.customer_id')->limit(1),
                $dir,
            );
        } else {
            $query->orderBy($safeSortBy, $dir);
        }

        return $query->paginate(max(1, min($perPage, 100)));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI theo từng trạng thái và tổng cước phí các đợt giao.
     * =====================================================================
     *
     * INPUT: array $scopeFilters (`customer_id`, `order_id`, `customer_stock_id`).
     * OUTPUT: array<string, int|float>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function summaryCounts(array $scopeFilters = []): array
    {
        $base = Shipment::query()
            ->forCustomer(isset($scopeFilters['customer_id']) ? (int) $scopeFilters['customer_id'] : null)
            ->forOrder(isset($scopeFilters['order_id']) ? (int) $scopeFilters['order_id'] : null)
            ->forCustomerStock(isset($scopeFilters['customer_stock_id']) ? (int) $scopeFilters['customer_stock_id'] : null);

        $rows = (clone $base)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->all();

        $counts = [
            'all'       => array_sum(array_map('intval', $rows)),
            'pending'   => (int) ($rows[ShipmentStatus::Pending->value] ?? 0),
            'delivered' => (int) ($rows[ShipmentStatus::Delivered->value] ?? 0),
        ];

        $counts['total_shipping_fee'] = (float) (clone $base)->sum('shipping_fee');

        return $counts;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tải chi tiết một phiếu giao kèm đầy đủ quan hệ hàng hóa & chứng từ.
     * =====================================================================
     *
     * INPUT: Shipment|int $shipment.
     * OUTPUT: Shipment.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function findDetail(Shipment|int $shipment): Shipment
    {
        $id = $shipment instanceof Shipment ? $shipment->id : $shipment;

        return Shipment::query()->with($this->detailRelations(true))->findOrFail($id);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh khách hàng phục vụ chọn người nhận khi tạo phiếu giao.
     * =====================================================================
     *
     * INPUT: string $keyword.
     * OUTPUT: Collection<int, Customer>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupCustomers(string $keyword = ''): Collection
    {
        $cleanKeyword = trim($keyword);

        return Customer::query()
            ->select(['id', 'name', 'phone', 'address'])
            ->when($cleanKeyword !== '', function ($q) use ($cleanKeyword): void {
                $like = "%{$cleanKeyword}%";
                $q->where(function ($sub) use ($like): void {
                    $sub->where('name', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhere('address', 'like', $like);
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh đơn hàng (ưu tiên đơn của khách đang chọn) khi tạo phiếu giao.
     * =====================================================================
     *
     * INPUT: string $keyword, ?int $customerId.
     * OUTPUT: array<int, array<string, mixed>>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupOrders(string $keyword = '', ?int $customerId = null): array
    {
        $cleanKeyword = trim($keyword);

        return Order::query()
            ->with(['customer:id,name,phone,address', 'items'])
            ->when($customerId !== null, fn ($q) => $q->where('customer_id', $customerId))
            ->when($cleanKeyword !== '', fn ($q) => $q->where('order_code', 'like', "%{$cleanKeyword}%"))
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(fn (Order $order): array => $this->formatLookupOrder($order, true))
            ->values()
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nạp dữ liệu ngữ cảnh tạo phiếu (`customer`, `order`, `selected_stock`, `available_stocks`).
     * =====================================================================
     *
     * INPUT: ?int $customerId, ?int $orderId, ?int $stockId.
     * OUTPUT: array{
     *     customer: ?Customer,
     *     order: ?array<string, mixed>,
     *     selected_stock: ?CustomerStock,
     *     available_stocks: Collection<int, CustomerStock>
     * }.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function lookupContext(?int $customerId = null, ?int $orderId = null, ?int $stockId = null): array
    {
        $selectedStock = null;
        if ($stockId !== null) {
            $selectedStock = CustomerStock::query()
                ->with($this->customerStockService->detailRelations(false))
                ->findOrFail($stockId);
            $customerId ??= $selectedStock->customer_id;
            $orderId ??= $selectedStock->order_id;
        }

        $order = null;
        if ($orderId !== null) {
            $order = Order::query()
                ->with(['customer:id,name,phone,address', 'items'])
                ->find($orderId);

            if ($order !== null && $customerId === null) {
                $customerId = $order->customer_id;
            }
        }

        $customer = $customerId !== null
            ? Customer::query()->select(['id', 'name', 'phone', 'address'])->find($customerId)
            : null;

        $availableStocks = new Collection();
        if ($customerId !== null || $orderId !== null) {
            $availableStocks = CustomerStock::query()
                ->with($this->customerStockService->detailRelations(false))
                ->forCustomer($customerId)
                ->forOrder($orderId)
                ->onlyAvailable(true)
                ->orderByDesc('id')
                ->limit(100)
                ->get();
        }

        return [
            'customer'         => $customer,
            'order'            => $order !== null ? $this->formatLookupOrder($order, false) : null,
            'selected_stock'   => $selectedStock,
            'available_stocks' => $availableStocks,
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách quan hệ Eloquent cần eager-load cho danh sách / chi tiết.
     * =====================================================================
     *
     * INPUT: bool $includeMediaAndOrder (`true` cho màn chi tiết, `false` cho bảng danh sách).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function detailRelations(bool $includeMediaAndOrder): array
    {
        $relations = [
            'customer:id,name,phone,address',
            'order:id,order_code,order_type,status',
            'shippingMethodConfig:id,code,name,group_type',
            'items.customerStock:id,remaining_qty,status',
            'items.order:id,order_code',
            'creator:id,name',
        ];

        if ($includeMediaAndOrder && class_exists(MediaAssetUsage::class)) {
            $relations[] = 'proofUsages.mediaAsset.media';
        }

        return $relations;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Chuẩn hóa dữ liệu đơn hàng phục vụ autocomplete và nạp prefill tạo phiếu.
     * =====================================================================
     *
     * INPUT: Order $order, bool $includeCustomer.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    private function formatLookupOrder(Order $order, bool $includeCustomer): array
    {
        $payload = [
            'id'                   => $order->id,
            'order_code'           => $order->order_code,
            'order_type'           => $order->order_type,
            'status'               => $order->status,
            'shipping_method'      => $order->shipping_method ?: 'express',
            'shipping_method_id'   => $order->shipping_method_id ? (int) $order->shipping_method_id : null,
            'shipping_driver_id'   => $order->shipping_driver_id ? (int) $order->shipping_driver_id : null,
            'driver_name'          => $order->driver_name,
            'driver_phone'         => $order->driver_phone,
            'driver_vehicle_plate' => $order->driver_vehicle_plate,
            'items'                => $order->items->map(fn ($item): array => [
                'order_item_id' => $item->id,
                'order_id'      => $order->id,
                'product_name'  => $item->product_name,
                'variant_name'  => $item->variant_name,
                'sku'           => $item->sku,
                'unit'          => $item->unit ?: 'cái',
                'quantity'      => (int) $item->quantity,
            ])->values()->all(),
        ];

        if ($includeCustomer) {
            $payload['customer_id'] = $order->customer_id;
            $payload['customer'] = $order->customer;
        }

        return $payload;
    }
}
