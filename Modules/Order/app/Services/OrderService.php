<?php

namespace Modules\Order\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Customer\Models\Customer;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Models\Order;
use Modules\Product\Enums\ProductStatus;
use Modules\Product\Models\Product;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service xử lý nghiệp vụ CRUD, tính tiền và lookup Order.
 * =====================================================================
 *
 * - options(): trả options trạng thái đơn, trạng thái thanh toán, phương thức, nguồn đơn.
 * - statusCounts(): thống kê nhanh số đơn theo từng trạng thái & tổng doanh thu.
 * - create() / update() / updateStatus() / delete(): CRUD trong DB::transaction
 *   kèm tự sinh `order_code`, tính tiền `subtotal`/`total_amount`, sync `order_items`
 *   và cập nhật `customers.last_order` (khi module Customer đang bật).
 * - lookupCustomers() / lookupProducts(): tra cứu nhanh khách hàng & sản phẩm
 *   phục vụ form tạo/sửa đơn mà không tạo phụ thuộc cứng.
 * =====================================================================
 */
class OrderService
{
    private readonly OrderItemSnapshotResolver $itemResolver;

    public function __construct(?OrderItemSnapshotResolver $itemResolver = null)
    {
        $this->itemResolver = $itemResolver ?? new OrderItemSnapshotResolver();
    }
    /**
     * CHỨC NĂNG: Trả cấu hình dropdown trạng thái & nguồn đơn hàng cho Frontend.
     * INPUT: không. OUTPUT: array<string, mixed>.
     */
    public function options(): array
    {
        return [
            'statuses'         => OrderStatus::options(),
            'payment_statuses' => OrderPaymentStatus::options(),
            'payment_methods'  => OrderPaymentMethod::options(),
            'sources'          => OrderSource::options(),
        ];
    }

    /**
     * CHỨC NĂNG: Thống kê KPI số lượng đơn theo trạng thái và doanh thu hợp lệ.
     * INPUT: không.
     * OUTPUT: array{all: int, pending: int, confirmed: int, in_production: int, shipping: int, completed: int, cancelled: int, total_revenue: float}.
     */
    public function statusCounts(): array
    {
        $row = Order::query()
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as pending_count', [OrderStatus::Pending->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as confirmed_count', [OrderStatus::Confirmed->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as in_production_count', [OrderStatus::InProduction->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as shipping_count', [OrderStatus::Shipping->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as completed_count', [OrderStatus::Completed->value])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as cancelled_count', [OrderStatus::Cancelled->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN status != ? THEN total_amount ELSE 0 END), 0) as total_revenue', [OrderStatus::Cancelled->value])
            ->first();

        return [
            'all'           => (int) ($row->total_all ?? 0),
            'pending'       => (int) ($row->pending_count ?? 0),
            'confirmed'     => (int) ($row->confirmed_count ?? 0),
            'in_production' => (int) ($row->in_production_count ?? 0),
            'shipping'      => (int) ($row->shipping_count ?? 0),
            'completed'     => (int) ($row->completed_count ?? 0),
            'cancelled'     => (int) ($row->cancelled_count ?? 0),
            'total_revenue' => (float) ($row->total_revenue ?? 0),
        ];
    }

    /**
     * CHỨC NĂNG: Tìm nhanh khách hàng để điền thông tin người đặt/giao hàng.
     * INPUT: ?string $search, int $limit, array<int, int> $ids. OUTPUT: array<int, array<string, mixed>>.
     *
     * @param  array<int, int>  $ids
     */
    public function lookupCustomers(?string $search = null, int $limit = 15, array $ids = []): array
    {
        if (! class_exists(Customer::class)) {
            return [];
        }

        $safeLimit = min(max($limit, 1), 30);
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        $query = Customer::query();
        if ($cleanIds !== []) {
            $query->whereIn('id', $cleanIds);
        } else {
            $query->search($search)
                ->orderByDesc('id')
                ->limit($safeLimit);
        }

        return $query
            ->get(['id', 'name', 'phone', 'address', 'note', 'is_active', 'last_order'])
            ->map(static fn (Customer $c): array => [
                'id'         => (int) $c->id,
                'name'       => $c->name,
                'phone'      => $c->phone,
                'address'    => $c->address,
                'note'       => $c->note,
                'is_active'  => (bool) $c->is_active,
                'last_order' => $c->last_order?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Tìm nhanh sản phẩm + danh sách SKU (SKU mặc định & SKU biến thể) để thêm/sửa đơn hàng.
     * INPUT: ?string $search, int $limit, array<int, int> $ids.
     * OUTPUT: array<int, array<string, mixed>>.
     *
     * @param  array<int, int>  $ids
     */
    public function lookupProducts(?string $search = null, int $limit = 15, array $ids = []): array
    {
        if (! class_exists(Product::class)) {
            return [];
        }

        $safeLimit = min(max($limit, 1), 30);
        $cleanIds = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));

        $query = Product::query()
            ->with(['variants' => static fn ($q) => $q->where('is_active', true)->orderBy('sort_order')]);

        if ($cleanIds !== []) {
            $query->whereIn('id', $cleanIds);
        } else {
            $query->where('status', '!=', ProductStatus::Inactive->value)
                ->search($search)
                ->orderByDesc('is_featured')
                ->orderByDesc('id')
                ->limit($safeLimit);
        }

        return $query->get()
            ->map(static function (Product $p): array {
                $unit = (string) ($p->unit ?: 'cái');
                $variantItems = $p->variants->map(static fn ($v): array => [
                    'id'         => (int) $v->id,
                    'name'       => $v->name,
                    'sku'        => $v->sku,
                    'price'      => (float) $v->price,
                    'unit'       => (string) ($v->unit ?: $unit),
                    'is_default' => (bool) $v->is_default,
                ])->values()->all();

                $skuOptions = [];
                if ($p->sku !== null && trim((string) $p->sku) !== '') {
                    $defaultSku = trim((string) $p->sku);
                    $skuOptions[] = [
                        'key'          => 'default:' . $p->id,
                        'sku'          => $defaultSku,
                        'variant_id'   => null,
                        'variant_name' => null,
                        'name'         => 'Mặc định',
                        'label'        => $defaultSku . ' (Mặc định)',
                        'price'        => (float) $p->price,
                        'unit'         => $unit,
                        'is_default'   => $variantItems === [],
                    ];
                }

                foreach ($variantItems as $v) {
                    if (empty($v['sku'])) {
                        continue;
                    }
                    $skuOptions[] = [
                        'key'          => 'variant:' . $v['id'],
                        'sku'          => (string) $v['sku'],
                        'variant_id'   => (int) $v['id'],
                        'variant_name' => (string) $v['name'],
                        'name'         => (string) $v['name'],
                        'label'        => $v['sku'] . ' — ' . $v['name'],
                        'price'        => (float) $v['price'],
                        'unit'         => (string) ($v['unit'] ?: $unit),
                        'is_default'   => (bool) $v['is_default'],
                    ];
                }

                return [
                    'id'           => (int) $p->id,
                    'name'         => $p->name,
                    'sku'          => $p->sku,
                    'price'        => (float) $p->price,
                    'unit'         => $unit,
                    'status'       => $p->status,
                    'has_variants' => (bool) $p->has_variants,
                    'variants'     => $variantItems,
                    'sku_options'  => $skuOptions,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * CHỨC NĂNG: Danh sách quan hệ eager-load chuẩn khi trả về `OrderResource`.
     * INPUT: không. OUTPUT: array<int, string>.
     */
    public function detailRelations(): array
    {
        $relations = ['items'];
        if (class_exists(Customer::class)) {
            $relations[] = 'customer';
        }
        if (class_exists(MediaAssetUsage::class)) {
            $relations[] = 'attachmentUsages.mediaAsset.media';
        }

        return $relations;
    }

    /**
     * CHỨC NĂNG: Tạo mới đơn hàng kèm đồng bộ hạng mục sản phẩm và cập nhật khách hàng.
     * INPUT: array<string, mixed> $data, ?int $userId. OUTPUT: Order.
     */
    public function create(array $data, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($data, $userId): Order {
            $items = $this->normalizeItems($data['items'] ?? []);
            $subtotal = $this->sumItemsSubtotal($items);
            $discount = max(0, (float) ($data['discount_amount'] ?? 0));
            $shipping = max(0, (float) ($data['shipping_fee'] ?? 0));
            $total = max(0, $subtotal - $discount + $shipping);

            $status = (string) ($data['status'] ?? OrderStatus::Pending->value);
            $paymentStatus = (string) ($data['payment_status'] ?? OrderPaymentStatus::Unpaid->value);
            $paidAmount = $this->resolvePaidAmount($data, $paymentStatus, $total);

            $customerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
            if ($customerId === null && class_exists(Customer::class) && (! empty($data['create_customer']) || trim((string) ($data['customer_name'] ?? '')) !== '')) {
                $newCustomer = Customer::query()->create([
                    'name'       => trim((string) ($data['customer_name'] ?? '')),
                    'phone'      => trim((string) ($data['customer_phone'] ?? '')),
                    'address'    => $this->nullableTrim($data['customer_address'] ?? null),
                    'note'       => $this->nullableTrim($data['customer_note'] ?? null),
                    'is_active'  => true,
                    'last_order' => now(),
                ]);
                $customerId = (int) $newCustomer->id;
            }

            $attributes = [
                'order_code'             => $this->resolveOrderCode($data['order_code'] ?? null),
                'customer_id'            => $customerId,
                'conversation_id'        => ! empty($data['conversation_id']) ? (int) $data['conversation_id'] : null,
                'status'                 => $status,
                'payment_status'         => $paymentStatus,
                'payment_method'         => $this->nullableTrim($data['payment_method'] ?? null),
                'source'                 => (string) ($data['source'] ?? OrderSource::Admin->value),
                'delivery_type'          => $this->nullableTrim($data['delivery_type'] ?? null) ?? 'one_time',
                'shipping_method'        => $this->nullableTrim($data['shipping_method'] ?? null) ?? 'express',
                'shipping_tracking_code' => $this->nullableTrim($data['shipping_tracking_code'] ?? null),
                'subtotal'               => $subtotal,
                'discount_amount'        => $discount,
                'shipping_fee'           => $shipping,
                'total_amount'           => $total,
                'paid_amount'            => $paidAmount,
                'expected_delivery_at'   => ! empty($data['expected_delivery_at']) ? Carbon::parse((string) $data['expected_delivery_at']) : null,
                'cancel_reason'          => $this->nullableTrim($data['cancel_reason'] ?? null),
                'note'                   => $this->nullableTrim($data['note'] ?? null),
                'internal_note'          => $this->nullableTrim($data['internal_note'] ?? null),
                'created_by'             => $userId,
                'updated_by'             => $userId,
            ];

            $attributes = array_merge($attributes, $this->resolveLifecycleTimestamps(null, $status));

            $order = Order::query()->create($attributes);
            $this->syncItems($order, $items);
            $this->syncAttachments($order, $data);
            $this->refreshCustomerLastOrder($order->customer_id ? (int) $order->customer_id : null);

            return $order->fresh($this->detailRelations());
        });
    }

    /**
     * CHỨC NĂNG: Cập nhật toàn bộ thông tin đơn hàng và tính lại tổng tiền.
     * INPUT: Order $order, array<string, mixed> $data, ?int $userId. OUTPUT: Order.
     */
    public function update(Order $order, array $data, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $data, $userId): Order {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $hasItems = array_key_exists('items', $data) && is_array($data['items']);
            $items = $hasItems ? $this->normalizeItems($data['items']) : null;
            $subtotal = $items !== null ? $this->sumItemsSubtotal($items) : (float) $locked->subtotal;

            $discount = array_key_exists('discount_amount', $data)
                ? max(0, (float) ($data['discount_amount'] ?? 0))
                : (float) $locked->discount_amount;
            $shipping = array_key_exists('shipping_fee', $data)
                ? max(0, (float) ($data['shipping_fee'] ?? 0))
                : (float) $locked->shipping_fee;
            $total = max(0, $subtotal - $discount + $shipping);

            $nextStatus = (string) ($data['status'] ?? $locked->status);
            $nextPaymentStatus = (string) ($data['payment_status'] ?? $locked->payment_status);

            $attributes = [
                'subtotal'        => $subtotal,
                'discount_amount' => $discount,
                'shipping_fee'    => $shipping,
                'total_amount'    => $total,
                'updated_by'      => $userId,
            ];

            $previousCustomerId = $locked->customer_id ? (int) $locked->customer_id : null;

            if (array_key_exists('customer_id', $data)) {
                $attributes['customer_id'] = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
            }
            if (empty($attributes['customer_id'] ?? $locked->customer_id) && ! empty($data['create_customer']) && class_exists(Customer::class)) {
                $newCustomer = Customer::query()->create([
                    'name'       => trim((string) ($data['customer_name'] ?? '')),
                    'phone'      => trim((string) ($data['customer_phone'] ?? '')),
                    'address'    => $this->nullableTrim($data['customer_address'] ?? null),
                    'note'       => $this->nullableTrim($data['customer_note'] ?? null),
                    'is_active'  => true,
                    'last_order' => $locked->created_at ?? now(),
                ]);
                $attributes['customer_id'] = (int) $newCustomer->id;
            }
            if (array_key_exists('conversation_id', $data)) {
                $attributes['conversation_id'] = ! empty($data['conversation_id']) ? (int) $data['conversation_id'] : null;
            }
            if (array_key_exists('status', $data)) {
                $attributes['status'] = $nextStatus;
            }
            if (array_key_exists('payment_status', $data)) {
                $attributes['payment_status'] = $nextPaymentStatus;
            }
            if (array_key_exists('payment_method', $data)) {
                $attributes['payment_method'] = $this->nullableTrim($data['payment_method']);
            }
            if (array_key_exists('source', $data)) {
                $attributes['source'] = (string) ($data['source'] ?: OrderSource::Admin->value);
            }
            if (array_key_exists('delivery_type', $data)) {
                $attributes['delivery_type'] = $this->nullableTrim($data['delivery_type']) ?? 'one_time';
            }
            if (array_key_exists('shipping_method', $data)) {
                $attributes['shipping_method'] = $this->nullableTrim($data['shipping_method']) ?? 'express';
            }
            if (array_key_exists('shipping_tracking_code', $data)) {
                $attributes['shipping_tracking_code'] = $this->nullableTrim($data['shipping_tracking_code']);
            }
            if (array_key_exists('paid_amount', $data) || array_key_exists('payment_status', $data)) {
                $attributes['paid_amount'] = $this->resolvePaidAmount($data, $nextPaymentStatus, $total, (float) $locked->paid_amount);
            }
            if (array_key_exists('expected_delivery_at', $data)) {
                $attributes['expected_delivery_at'] = ! empty($data['expected_delivery_at'])
                    ? Carbon::parse((string) $data['expected_delivery_at'])
                    : null;
            }
            if (array_key_exists('cancel_reason', $data)) {
                $attributes['cancel_reason'] = $this->nullableTrim($data['cancel_reason']);
            }
            if (array_key_exists('note', $data)) {
                $attributes['note'] = $this->nullableTrim($data['note']);
            }
            if (array_key_exists('internal_note', $data)) {
                $attributes['internal_note'] = $this->nullableTrim($data['internal_note']);
            }

            $attributes = array_merge($attributes, $this->resolveLifecycleTimestamps($locked, $nextStatus));

            $locked->update($attributes);

            if ($items !== null) {
                $this->syncItems($locked, $items);
            }

            $this->syncAttachments($locked, $data);

            $currentCustomerId = $locked->customer_id ? (int) $locked->customer_id : null;
            $this->refreshCustomerLastOrder($currentCustomerId);
            if ($previousCustomerId !== null && $previousCustomerId !== $currentCustomerId) {
                $this->refreshCustomerLastOrder($previousCustomerId);
            }

            return $locked->fresh($this->detailRelations());
        });
    }

    /**
     * CHỨC NĂNG: Cập nhật nhanh trạng thái đơn / trạng thái thanh toán.
     * INPUT: Order $order, array<string, mixed> $data, ?int $userId. OUTPUT: Order.
     */
    public function updateStatus(Order $order, array $data, ?int $userId = null): Order
    {
        return $this->update($order, $data, $userId);
    }

    /**
     * CHỨC NĂNG: Xóa mềm đơn hàng.
     * INPUT: Order $order. OUTPUT: void.
     */
    public function delete(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $customerId = $order->customer_id ? (int) $order->customer_id : null;
            $order->delete();
            $this->refreshCustomerLastOrder($customerId);
        });
    }

    /**
     * CHỨC NĂNG: Sinh mã đơn hàng duy nhất dạng `ORD-YYYYMMDD-XXXX` nếu người dùng không nhập sẵn.
     * INPUT: ?string $requestedCode. OUTPUT: string.
     */
    private function resolveOrderCode(?string $requestedCode): string
    {
        $clean = strtoupper(trim((string) $requestedCode));
        if ($clean !== '') {
            return $clean;
        }

        $prefix = 'ORD-' . now()->format('Ymd') . '-';
        do {
            $candidate = $prefix . strtoupper(Str::random(4));
        } while (Order::withTrashed()->where('order_code', $candidate)->exists());

        return $candidate;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa mảng `order_items`, tự liên kết SKU mặc định/biến thể và snapshot giá/tên lúc lên đơn.
     * INPUT: array<int, array<string, mixed>> $rows.
     * OUTPUT: array<int, array<string, mixed>>.
     */
    private function normalizeItems(array $rows): array
    {
        return $this->itemResolver->resolveAll($rows);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function sumItemsSubtotal(array $items): float
    {
        $sum = 0.0;
        foreach ($items as $item) {
            $sum += (float) ($item['line_total'] ?? 0);
        }

        return round($sum, 2);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     */
    private function syncItems(Order $order, array $items): void
    {
        $order->items()->delete();
        if ($items !== []) {
            $order->items()->createMany($items);
        }
    }

    /**
     * CHỨC NĂNG: Tính `paid_amount` phù hợp trạng thái thanh toán (auto fill nếu đặt `paid`).
     * INPUT: array $data, string $paymentStatus, float $total, float $currentPaid. OUTPUT: float.
     */
    private function resolvePaidAmount(array $data, string $paymentStatus, float $total, float $currentPaid = 0.0): float
    {
        if (array_key_exists('paid_amount', $data) && $data['paid_amount'] !== null && $data['paid_amount'] !== '') {
            $explicit = max(0, (float) $data['paid_amount']);
            if ($paymentStatus === OrderPaymentStatus::Paid->value && $explicit === 0.0 && $total > 0) {
                return $total;
            }

            return $explicit;
        }

        return match ($paymentStatus) {
            OrderPaymentStatus::Paid->value     => $total,
            OrderPaymentStatus::Unpaid->value   => 0.0,
            OrderPaymentStatus::Refunded->value => 0.0,
            default                             => $currentPaid,
        };
    }

    /**
     * CHỨC NĂNG: Ghi nhận các mốc thời gian xác nhận / hoàn thành / hủy đơn.
     * INPUT: ?Order $existing, string $nextStatus. OUTPUT: array<string, mixed>.
     */
    private function resolveLifecycleTimestamps(?Order $existing, string $nextStatus): array
    {
        $now = now();
        $result = [];

        if (
            in_array($nextStatus, [OrderStatus::Confirmed->value, OrderStatus::InProduction->value, OrderStatus::Shipping->value, OrderStatus::Completed->value], true)
            && ($existing === null || $existing->confirmed_at === null)
        ) {
            $result['confirmed_at'] = $now;
        }

        if ($nextStatus === OrderStatus::Completed->value && ($existing === null || $existing->completed_at === null)) {
            $result['completed_at'] = $now;
        }

        if ($nextStatus === OrderStatus::Cancelled->value && ($existing === null || $existing->cancelled_at === null)) {
            $result['cancelled_at'] = $now;
        }

        return $result;
    }

    /**
     * CHỨC NĂNG: Tính lại mốc `customers.last_order` theo đơn hàng mới nhất còn hiệu lực (`MAX(created_at)`).
     * INPUT: ?int $customerId. OUTPUT: void.
     */
    private function refreshCustomerLastOrder(?int $customerId): void
    {
        if (! $customerId || ! class_exists(Customer::class)) {
            return;
        }

        $latestCreatedAt = Order::query()
            ->where('customer_id', $customerId)
            ->max('created_at');

        Customer::query()
            ->where('id', $customerId)
            ->update(['last_order' => $latestCreatedAt]);
    }

    /**
     * CHỨC NĂNG: Đồng bộ danh sách tệp đính kèm đơn hàng (`order.attachments`).
     * INPUT: Order $order, array<string, mixed> $data. OUTPUT: void.
     */
    private function syncAttachments(Order $order, array $data): void
    {
        if (
            ! array_key_exists('attachment_media_ids', $data)
            || ! is_array($data['attachment_media_ids'])
            || ! interface_exists(MediaUsageServiceContract::class)
            || ! app()->bound(MediaUsageServiceContract::class)
        ) {
            return;
        }

        $ids = array_values(array_unique(array_filter(
            array_map('intval', $data['attachment_media_ids']),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            $order->detachAllMedia('attachments');

            return;
        }

        $order->syncMedia($ids, 'attachments');
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
