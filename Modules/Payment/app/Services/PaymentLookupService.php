<?php

namespace Modules\Payment\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Customer\Models\Customer;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Models\Order;
use Modules\Payment\Enums\PaymentMethod;
use Modules\Payment\Enums\PaymentStatus;
use Modules\Payment\Enums\PaymentTransactionType;
use Modules\Payment\Models\Payment;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service tra cứu, lọc phân trang và thống kê KPI Thanh toán (`Payment`).
 * =====================================================================
 *
 * Tách toàn bộ truy vấn đọc/lọc/KPI khỏi `PaymentService` và `PaymentController`
 * để giữ tầng Controller mỏng và giữ mọi Service `< 450` dòng theo chuẩn kiến trúc.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options(): cấu hình tùy chọn loại giao dịch, phương thức và trạng thái.
 * - detailRelations(bool $includeMedia): danh sách quan hệ Eloquent cần eager-load.
 * - paginate(array $filters, int $perPage, string $sortBy, string $sortDesc): phân trang & lọc.
 * - summaryCounts(array $scopeFilters): thống kê KPI thực thu ròng, tổng thu, hoàn tiền, chờ XN.
 * - lookupShipmentMap(array $shipmentIds): tra cứu map `shipment_id => shipment_code` an toàn.
 * - lookupOrders(?string $keyword, ?int $customerId): tra cứu đơn hàng + công nợ cho popup/filter.
 * - lookupShipments(?int $orderId, ?int $customerId): tra cứu đợt giao theo đơn/khách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bộ lọc query, phạm vi đơn/khách/đợt giao hoặc danh sách ID đợt giao.
 * - OUTPUT: Options, Paginator `Payment`, KPI summary hoặc danh sách lookup gọn.
 * =====================================================================
 */
class PaymentLookupService
{
    private const SORTABLE_COLUMNS = [
        'id',
        'payment_code',
        'customer_name',
        'amount',
        'method',
        'status',
        'paid_at',
        'created_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả cấu hình tùy chọn dropdown cho giao diện `Payment`.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function options(): array
    {
        return [
            'transaction_types' => PaymentTransactionType::toOptions(),
            'methods'           => PaymentMethod::toOptions(),
            'statuses'          => PaymentStatus::toOptions(),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả danh sách quan hệ Eloquent cần eager-load cho danh sách / chi tiết.
     * =====================================================================
     *
     * INPUT: bool $includeMedia (`true` nếu cần nạp kèm chứng từ `payment.receipts`).
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function detailRelations(bool $includeMedia): array
    {
        $relations = [
            'order:id,order_code,total_amount,paid_amount,payment_status,customer_id',
            'customer:id,name,phone',
            'creator:id,name',
            'confirmer:id,name',
        ];

        if ($includeMedia && class_exists(MediaAssetUsage::class)) {
            $relations[] = 'receiptUsages.mediaAsset.media';
        }

        return $relations;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn danh sách giao dịch thanh toán có phân trang & bộ lọc.
     * =====================================================================
     *
     * INPUT: array $filters, int $perPage, string $sortBy, string $sortDesc.
     * OUTPUT: LengthAwarePaginator<Payment>.
     * SIDE EFFECT: Chỉ đọc DB (`payments`, `orders`, `customers`, `users`).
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

        $paidFrom = isset($filters['paid_from']) ? trim((string) $filters['paid_from']) : '';
        $paidTo = isset($filters['paid_to']) ? trim((string) $filters['paid_to']) : '';

        $query = Payment::query()
            ->with($this->detailRelations(false))
            ->search($filters['q'] ?? null)
            ->status($filters['status'] ?? null)
            ->transactionType($filters['transaction_type'] ?? null)
            ->method($filters['method'] ?? null)
            ->forOrder(isset($filters['order_id']) && $filters['order_id'] !== '' ? (int) $filters['order_id'] : null)
            ->forCustomer(isset($filters['customer_id']) && $filters['customer_id'] !== '' ? (int) $filters['customer_id'] : null)
            ->forShipment(isset($filters['shipment_id']) && $filters['shipment_id'] !== '' ? (int) $filters['shipment_id'] : null);

        if ($paidFrom !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidFrom) === 1) {
            $query->whereDate('paid_at', '>=', $paidFrom);
        }
        if ($paidTo !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $paidTo) === 1) {
            $query->whereDate('paid_at', '<=', $paidTo);
        }

        if ($safeSortBy === 'customer_name') {
            $query->orderBy(
                Customer::query()->select('name')->whereColumn('customers.id', 'payments.customer_id')->limit(1),
                $dir,
            );
        } else {
            $query->orderBy($safeSortBy, $dir);
        }

        return $query->paginate(max(1, min($perPage, 100)));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thống kê KPI thu/chi theo trạng thái và dòng tiền thực nhận.
     * =====================================================================
     *
     * INPUT: array $scopeFilters (`order_id`, `customer_id`, `shipment_id`).
     * OUTPUT: array<string, int|float>.
     * SIDE EFFECT: Chỉ đọc DB.
     * =====================================================================
     */
    public function summaryCounts(array $scopeFilters = []): array
    {
        $row = Payment::query()
            ->forOrder(isset($scopeFilters['order_id']) && $scopeFilters['order_id'] !== '' ? (int) $scopeFilters['order_id'] : null)
            ->forCustomer(isset($scopeFilters['customer_id']) && $scopeFilters['customer_id'] !== '' ? (int) $scopeFilters['customer_id'] : null)
            ->forShipment(isset($scopeFilters['shipment_id']) && $scopeFilters['shipment_id'] !== '' ? (int) $scopeFilters['shipment_id'] : null)
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [PaymentStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed_count', [PaymentStatus::Confirmed->value])
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as confirmed_in',
                [PaymentStatus::Confirmed->value, PaymentTransactionType::Payment->value],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as confirmed_refund',
                [PaymentStatus::Confirmed->value, PaymentTransactionType::Refund->value],
            )
            ->selectRaw(
                'SUM(CASE WHEN status = ? AND transaction_type = ? THEN amount ELSE 0 END) as pending_in',
                [PaymentStatus::Pending->value, PaymentTransactionType::Payment->value],
            )
            ->first();

        $confirmedIn = round((float) ($row?->confirmed_in ?? 0), 2);
        $confirmedRefund = round((float) ($row?->confirmed_refund ?? 0), 2);

        return [
            'all'                     => (int) ($row?->total_all ?? 0),
            'pending'                 => (int) ($row?->pending_count ?? 0),
            'confirmed'               => (int) ($row?->confirmed_count ?? 0),
            'total_confirmed_payment' => $confirmedIn,
            'total_confirmed_refund'  => $confirmedRefund,
            'net_collected'           => round(max(0.0, $confirmedIn - $confirmedRefund), 2),
            'pending_amount'          => round((float) ($row?->pending_in ?? 0), 2),
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lấy bản đồ `shipment_id => shipment_code` an toàn không import chéo module.
     * =====================================================================
     *
     * INPUT: array<int, int> $shipmentIds.
     * OUTPUT: array<int, string>.
     * SIDE EFFECT: Đọc nhẹ bảng `shipments` nếu module `Shipping` đã cài đặt.
     * =====================================================================
     */
    public function lookupShipmentMap(array $shipmentIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $shipmentIds), fn (int $id) => $id > 0)));
        if ($ids === [] || ! Schema::hasTable('shipments')) {
            return [];
        }

        return DB::table('shipments')
            ->whereIn('id', $ids)
            ->pluck('shipment_code', 'id')
            ->mapWithKeys(fn ($code, $id) => [(int) $id => (string) $code])
            ->all();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm nhanh đơn hàng kèm số tiền còn phải thu phục vụ đối soát.
     * =====================================================================
     *
     * INPUT: ?string $keyword, ?int $customerId.
     * OUTPUT: Collection<int, array<string, mixed>> (tối đa 20 đơn mới nhất).
     * SIDE EFFECT: Chỉ đọc bảng `orders` và `customers`.
     * =====================================================================
     */
    public function lookupOrders(?string $keyword = null, ?int $customerId = null): Collection
    {
        $clean = trim((string) $keyword);

        return Order::query()
            ->with('customer:id,name,phone')
            ->when($customerId !== null, fn ($q) => $q->where('customer_id', $customerId))
            ->when($clean !== '', function ($q) use ($clean): void {
                $like = "%{$clean}%";
                $q->where(function ($sub) use ($like): void {
                    $sub->where('order_code', 'like', $like)
                        ->orWhereHas('customer', fn ($cq) => $cq->where('name', 'like', $like)->orWhere('phone', 'like', $like));
                });
            })
            ->orderByDesc('id')
            ->limit(20)
            ->get()
            ->map(static function (Order $order): array {
                $total = round((float) $order->total_amount, 2);
                $paid = round((float) $order->paid_amount, 2);

                return [
                    'id'               => $order->id,
                    'order_code'       => $order->order_code,
                    'customer_id'      => $order->customer_id,
                    'customer_name'    => $order->customer?->name,
                    'customer_phone'   => $order->customer?->phone,
                    'total_amount'     => $total,
                    'paid_amount'      => $paid,
                    'remaining_amount' => round(max(0.0, $total - $paid), 2),
                    'payment_status'   => $order->payment_status,
                    'status'           => $order->status,
                ];
            })
            ->values();
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tra cứu đợt giao hàng theo `order_id`/`customer_id` từ bảng `shipments`.
     * =====================================================================
     *
     * INPUT: ?int $orderId, ?int $customerId.
     * OUTPUT: Collection<int, object> (tối đa 30 phiếu giao gần nhất).
     * SIDE EFFECT: Chỉ đọc bảng `shipments` & `shipment_items` (an toàn nếu chưa bật Shipping).
     * =====================================================================
     */
    public function lookupShipments(?int $orderId = null, ?int $customerId = null): Collection
    {
        if (! Schema::hasTable('shipments')) {
            return collect();
        }

        $query = DB::table('shipments')
            ->select(['id', 'shipment_code', 'order_id', 'customer_id', 'status', 'shipping_fee', 'tracking_code', 'created_at'])
            ->whereNull('deleted_at');

        if ($orderId !== null) {
            $query->where(function ($q) use ($orderId): void {
                $q->where('order_id', $orderId);
                if (Schema::hasTable('shipment_items')) {
                    $q->orWhereIn('id', function ($sub) use ($orderId): void {
                        $sub->select('shipment_id')->from('shipment_items')->where('order_id', $orderId);
                    });
                }
            });
        } elseif ($customerId !== null) {
            $query->where('customer_id', $customerId);
        }

        return $query->orderByDesc('id')->limit(30)->get();
    }
}
