<?php

namespace Modules\Order\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contracts\ProductServiceDirectoryContract;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Customer\Models\Customer;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Contracts\ConsignmentStockGuardContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Contracts\PaymentLedgerGuardContract;
use Modules\Order\Enums\OrderDeliveryStatus;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderPaymentStatus;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Events\OrderCompleted;
use Modules\Order\Models\Order;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Facade điều phối nghiệp vụ CRUD, trạng thái và sự kiện cho module `Order`.
 * =====================================================================
 *
 * Điều phối các luồng nghiệp vụ chính trên `Order` và ủy quyền sang các service chuyên biệt:
 * - `OrderItemSnapshotResolver`: chuẩn hóa & gắn snapshot SKU/biến thể cho từng dòng hàng.
 * - `OrderLookupService`: thống kê KPI (`statusCounts`) và tra cứu khách hàng/sản phẩm.
 * - `OrderPricingService`: tính tiền hàng, phí dịch vụ in ly (`170đ/SP`), trả trước & sinh mã `ODR-...`.
 * - `OrderSyncService`: đồng bộ khách hàng, đính kèm, items, mốc lifecycle và guard liên module.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - options() / detailRelations(): cấu hình dropdown và quan hệ eager-load.
 * - statusCounts() / lookupCustomers() / lookupProducts(): ủy quyền `OrderLookupService`.
 * - create() / update() / updateStatus() / delete(): CRUD trong `DB::transaction` kèm phát `OrderCompleted`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu đã validate từ `FormRequest`, instance `Order` và ID người thao tác.
 * - OUTPUT: Instance `Order` đã nạp đủ quan hệ hoặc mảng cấu hình/tra cứu.
 * =====================================================================
 */
class OrderService
{
    public const SERVICE_FEE_PER_UNIT = OrderPricingService::SERVICE_FEE_PER_UNIT;

    private readonly OrderItemSnapshotResolver $itemResolver;

    private readonly OrderLookupService $lookupService;

    private readonly OrderPricingService $pricingService;

    private readonly OrderSyncService $syncService;

    /**
     * CHỨC NĂNG: Khởi tạo `OrderService` với đầy đủ service con (hỗ trợ DI lẫn `new OrderService()`).
     */
    public function __construct(
        ?OrderItemSnapshotResolver $itemResolver = null,
        ?ConsignmentStockGuardContract $consignmentGuard = null,
        ?OrderLookupService $lookupService = null,
        ?OrderPricingService $pricingService = null,
        ?OrderSyncService $syncService = null,
    ) {
        $this->itemResolver = $itemResolver ?? new OrderItemSnapshotResolver();
        $this->lookupService = $lookupService ?? new OrderLookupService();
        $this->pricingService = $pricingService ?? new OrderPricingService();
        $this->syncService = $syncService ?? new OrderSyncService($this->pricingService, $consignmentGuard);
    }

    /** CHỨC NĂNG: Trả cấu hình dropdown trạng thái, thanh toán, nguồn đơn, vận chuyển và đơn giá dịch vụ. */
    public function options(): array
    {
        $shippingDirectory = $this->syncService->resolveShippingDirectory();
        $productServiceDirectory = (interface_exists(ProductServiceDirectoryContract::class) && app()->bound(ProductServiceDirectoryContract::class))
            ? app(ProductServiceDirectoryContract::class)
            : null;

        return [
            'statuses'             => OrderStatus::options(),
            'payment_statuses'     => OrderPaymentStatus::options(),
            'delivery_statuses'    => OrderDeliveryStatus::options(),
            'payment_methods'      => OrderPaymentMethod::options(),
            'sources'              => OrderSource::options(),
            'order_types'          => OrderType::options(),
            'service_fee_per_unit' => self::SERVICE_FEE_PER_UNIT,
            'product_services'     => $productServiceDirectory?->serviceOptions(true) ?? [],
            'shipping_methods'     => $shippingDirectory?->methodOptions(true) ?? [],
            'shipping_drivers'     => $shippingDirectory?->driverOptions(true) ?? [],
        ];
    }

    /** CHỨC NĂNG: Tra cứu động danh mục phương thức vận chuyển & tài xế cho form Order. */
    public function lookupShipping(?int $shippingMethodId = null): array
    {
        $shippingDirectory = $this->syncService->resolveShippingDirectory();

        return [
            'shipping_methods' => $shippingDirectory?->methodOptions(true) ?? [],
            'shipping_drivers' => $shippingDirectory?->driverOptions(true, $shippingMethodId) ?? [],
        ];
    }

    /** CHỨC NĂNG: Thống kê KPI số đơn theo trạng thái và doanh thu hợp lệ. */
    public function statusCounts(): array
    {
        return $this->lookupService->statusCounts();
    }

    /**
     * CHỨC NĂNG: Tìm nhanh khách hàng CRM để điền thông tin người đặt/giao hàng.
     *
     * @param  array<int, int>  $ids
     */
    public function lookupCustomers(?string $search = null, int $limit = 15, array $ids = []): array
    {
        return $this->lookupService->lookupCustomers($search, $limit, $ids);
    }

    /**
     * CHỨC NĂNG: Tìm nhanh sản phẩm + biến thể kèm tồn kho (`stock_qty`) cho form Order.
     *
     * @param  array<int, int>  $ids
     */
    public function lookupProducts(?string $search = null, int $limit = 15, array $ids = []): array
    {
        return $this->lookupService->lookupProducts($search, $limit, $ids);
    }

    /** CHỨC NĂNG: Danh sách quan hệ eager-load chuẩn khi trả về `OrderResource`. */
    public function detailRelations(): array
    {
        $relations = ['items'];
        if (class_exists(Customer::class)) {
            $relations[] = 'customer';
        }
        if (class_exists(MediaAssetUsage::class)) {
            $relations[] = 'attachmentUsages.mediaAsset.media';
            $relations[] = 'items.attachmentUsages.mediaAsset.media';
        }

        return $relations;
    }

    /**
     * CHỨC NĂNG: Nạp batch trạng thái phiếu giao & tên phương thức vận chuyển qua Contract (tránh N+1 & phụ thuộc ngược).
     *
     * @param  iterable<int, Order>  $orders
     */
    public function hydrateDeliveryContext(iterable $orders): void
    {
        $list = collect($orders)->filter(static fn ($row): bool => $row instanceof Order)->values();
        if ($list->isEmpty()) {
            return;
        }

        $orderIds = $list->pluck('id')->map(static fn ($id): int => (int) $id)->all();

        $statusesByOrderId = [];
        if (interface_exists(OrderDeliveryWorkflowContract::class) && app()->bound(OrderDeliveryWorkflowContract::class)) {
            /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
            $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
            $statusesByOrderId = $deliveryWorkflow->activeShipmentStatusesByOrderIds($orderIds);
        }

        $paymentSummariesByOrderId = [];
        if (interface_exists(PaymentLedgerGuardContract::class) && app()->bound(PaymentLedgerGuardContract::class)) {
            /** @var PaymentLedgerGuardContract $paymentLedger */
            $paymentLedger = app(PaymentLedgerGuardContract::class);
            $paymentSummariesByOrderId = $paymentLedger->paymentSummariesByOrderIds($orderIds);
        }

        $methodLabels = ['by_id' => [], 'by_code' => []];
        if (interface_exists(ShippingDirectoryContract::class) && app()->bound(ShippingDirectoryContract::class)) {
            /** @var ShippingDirectoryContract $directory */
            $directory = app(ShippingDirectoryContract::class);
            $methodLabels = $directory->methodLabels();
        }

        foreach ($list as $order) {
            $orderId = (int) $order->id;
            $order->resolvedShipmentStatuses = $statusesByOrderId[$orderId] ?? [];
            $order->resolvedPaymentSummary = $paymentSummariesByOrderId[$orderId] ?? [
                'has_payments' => false,
                'net_paid'     => 0.0,
                'total_refund' => 0.0,
            ];

            $methodId = $order->shipping_method_id ? (int) $order->shipping_method_id : null;
            $methodCode = (string) ($order->shipping_method ?: 'pickup');
            $order->resolvedShippingMethodName = ($methodId !== null ? ($methodLabels['by_id'][$methodId] ?? null) : null)
                ?? ($methodLabels['by_code'][$methodCode] ?? null);
        }
    }

    /**
     * CHỨC NĂNG: Tạo mới đơn hàng trong `DB::transaction`, đồng bộ items/attachments/customer và phát `OrderCompleted`.
     * INPUT: array<string, mixed> $data, ?int $userId. OUTPUT: Order.
     * EXCEPTION/TRANSACTION: `DB::transaction` kèm khóa sinh mã đơn ngày bằng `lockForUpdate()`.
     *
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, ?int $userId = null): Order
    {
        $order = DB::transaction(function () use ($data, $userId): Order {
            $items = $this->itemResolver->resolveAll($data['items'] ?? []);
            $subtotal = $this->pricingService->sumItemsSubtotal($items);
            $serviceFee = $this->pricingService->sumServiceFee($items);
            $discount = max(0, (float) ($data['discount_amount'] ?? 0));
            $shipping = max(0, (float) ($data['shipping_fee'] ?? 0));
            $total = max(0, $subtotal + $serviceFee - $discount + $shipping);

            $status = (string) ($data['status'] ?? OrderStatus::Pending->value);
            $paymentStatus = (string) ($data['payment_status'] ?? OrderPaymentStatus::Unpaid->value);
            if ($status === OrderStatus::Completed->value && $total <= 0.0 && $paymentStatus !== OrderPaymentStatus::Refunded->value) {
                $paymentStatus = OrderPaymentStatus::Paid->value;
            }
            $orderType = (string) ($data['order_type'] ?? OrderType::OneTime->value);

            $attributes = array_merge(
                [
                    'order_code'             => $this->pricingService->resolveOrderCode($data['order_code'] ?? null),
                    'customer_id'            => $this->syncService->resolveOrCreateCustomerId($data),
                    'conversation_id'        => ! empty($data['conversation_id']) ? (int) $data['conversation_id'] : null,
                    'status'                 => $status,
                    'payment_status'         => $paymentStatus,
                    'payment_method'         => $this->syncService->nullableTrim($data['payment_method'] ?? null),
                    'source'                 => (string) ($data['source'] ?? OrderSource::Admin->value),
                    'order_type'             => $orderType,
                    'is_urgent'              => (bool) ($data['is_urgent'] ?? false),
                    'delivery_type'          => $this->syncService->nullableTrim($data['delivery_type'] ?? null) ?? ($orderType === OrderType::Consignment->value ? 'multiple' : 'one_time'),
                    'shipping_tracking_code' => $this->syncService->nullableTrim($data['shipping_tracking_code'] ?? null),
                    'subtotal'               => $subtotal,
                    'discount_amount'        => $discount,
                    'shipping_fee'           => $shipping,
                    'service_fee'            => $serviceFee,
                    'total_amount'           => $total,
                    'paid_amount'            => $this->pricingService->resolvePaidAmount($data, $paymentStatus, $total),
                    'expected_delivery_at'   => ! empty($data['expected_delivery_at']) ? Carbon::parse((string) $data['expected_delivery_at']) : null,
                    'cancel_reason'          => $this->syncService->nullableTrim($data['cancel_reason'] ?? null),
                    'note'                   => $this->syncService->nullableTrim($data['note'] ?? null),
                    'internal_note'          => $this->syncService->nullableTrim($data['internal_note'] ?? null),
                    'created_by'             => $userId,
                    'updated_by'             => $userId,
                ],
                $this->syncService->resolveShippingAttributes($data, null),
                $this->syncService->resolveLifecycleTimestamps(null, $status),
            );
            $order = Order::query()->create($attributes);
            $this->syncService->syncItems($order, $items);

            $inventoryReservation = $this->syncService->resolveInventoryReservation();
            if ($inventoryReservation !== null) {
                if ($status === OrderStatus::Completed->value) {
                    $inventoryReservation->completeReservation((int) $order->id, $userId);
                } elseif ($status !== OrderStatus::Cancelled->value && $status !== OrderStatus::Draft->value) {
                    $inventoryReservation->syncReservation((int) $order->id, $userId);
                }
            }

            $this->syncService->syncAttachments($order, $data);
            $this->syncService->refreshCustomerLastOrder($order->customer_id ? (int) $order->customer_id : null);

            $fresh = $order->fresh($this->detailRelations());
            $this->hydrateDeliveryContext([$fresh]);

            return $fresh;
        });

        if ($order->status === OrderStatus::Completed->value) {
            OrderCompleted::dispatch(
                (int) $order->id,
                (string) $order->order_code,
                (string) ($order->order_type ?: OrderType::OneTime->value),
                $order->customer_id ? (int) $order->customer_id : null,
                $userId,
            );
        }

        return $order;
    }

    /**
     * CHỨC NĂNG: Cập nhật đơn hàng, khóa chỉnh sửa nếu đơn đã `Hoàn thành`/`Đã hủy` (trừ đổi trạng thái qua workflow)
     *            và kiểm tra toàn vẹn kho ký gửi.
     * INPUT: Order $order, array<string, mixed> $data, ?int $userId, bool $isWorkflowTransition. OUTPUT: Order.
     * EXCEPTION/TRANSACTION: `DB::transaction` + `lockForUpdate()`; ném `ValidationException` (422) nếu đơn đã khóa sửa.
     *
     * @param  array<string, mixed>  $data
     */
    public function update(Order $order, array $data, ?int $userId = null, bool $isWorkflowTransition = false): Order
    {
        $shouldDispatchCompleted = false;

        $updated = DB::transaction(function () use ($order, $data, $userId, $isWorkflowTransition, &$shouldDispatchCompleted): Order {
            /** @var Order $locked */
            $locked = Order::query()->with('items')->lockForUpdate()->findOrFail($order->id);

            $previousStatus = (string) $locked->status;
            if ($previousStatus === OrderStatus::Cancelled->value) {
                throw ValidationException::withMessages([
                    'order' => ['Đơn hàng đã hủy, toàn bộ thao tác đã bị khóa.'],
                ]);
            }
            if (! $isWorkflowTransition && $previousStatus === OrderStatus::Completed->value) {
                throw ValidationException::withMessages([
                    'order' => ['Đơn hàng đã Hoàn thành, không thể chỉnh sửa nội dung đơn hàng.'],
                ]);
            }

            $nextStatus = (string) ($data['status'] ?? $locked->status);
            $nextPaymentStatus = (string) ($data['payment_status'] ?? $locked->payment_status);

            if ($previousStatus === OrderStatus::Completed->value && $nextStatus === OrderStatus::Cancelled->value) {
                throw ValidationException::withMessages([
                    'status' => ['Đơn hàng đã Hoàn thành, không thể hủy đơn hàng.'],
                ]);
            }

            $hasItems = array_key_exists('items', $data) && is_array($data['items']);
            $items = $hasItems ? $this->itemResolver->resolveAll($data['items'], $locked->items) : null;

            $guard = $this->syncService->resolveConsignmentGuard();
            $isStockLocked = $guard !== null && $guard->hasStockForOrder((int) $locked->id);

            if ($isStockLocked) {
                $currentOrderType = (string) ($locked->order_type ?: OrderType::OneTime->value);
                if (array_key_exists('order_type', $data) && (string) $data['order_type'] !== $currentOrderType) {
                    throw ValidationException::withMessages(['order_type' => ['Đơn hàng đã nhập kho ký gửi, không thể thay đổi loại đơn hàng.']]);
                }
                if ($items !== null && $this->pricingService->itemsChanged($locked, $items)) {
                    throw ValidationException::withMessages(['items' => ['Đơn hàng đã nhập kho ký gửi, không thể sửa đổi sản phẩm hoặc số lượng.']]);
                }
                if ($nextStatus === OrderStatus::Cancelled->value && $previousStatus !== OrderStatus::Cancelled->value) {
                    if ($guard->hasDispatchedStockForOrder((int) $locked->id)) {
                        throw ValidationException::withMessages(['status' => ['Đơn ký gửi đã có đợt xuất kho cho khách, không thể hủy đơn hàng.']]);
                    }
                    $guard->revokeStockForCancelledOrder((int) $locked->id, $userId);
                }
            }

            $subtotal = $items !== null ? $this->pricingService->sumItemsSubtotal($items) : (float) $locked->subtotal;
            $serviceFee = ($items !== null && ! $isStockLocked) ? $this->pricingService->sumServiceFee($items) : (float) ($locked->service_fee ?? 0);
            $discount = array_key_exists('discount_amount', $data) ? max(0, (float) ($data['discount_amount'] ?? 0)) : (float) $locked->discount_amount;
            $shipping = array_key_exists('shipping_fee', $data) ? max(0, (float) ($data['shipping_fee'] ?? 0)) : (float) $locked->shipping_fee;
            $total = max(0, $subtotal + $serviceFee - $discount + $shipping);
            if ($nextStatus === OrderStatus::Completed->value && $total <= 0.0 && $nextPaymentStatus !== OrderPaymentStatus::Refunded->value) {
                $nextPaymentStatus = OrderPaymentStatus::Paid->value;
                $data['payment_status'] = OrderPaymentStatus::Paid->value;
            }

            $attributes = array_merge(
                [
                    'subtotal'        => $subtotal,
                    'discount_amount' => $discount,
                    'shipping_fee'    => $shipping,
                    'service_fee'     => $serviceFee,
                    'total_amount'    => $total,
                    'updated_by'      => $userId,
                ],
                $this->syncService->extractUpdatableAttributes($locked, $data, $nextStatus, $nextPaymentStatus, $total),
                $this->syncService->resolveLifecycleTimestamps($locked, $nextStatus),
            );

            $previousCustomerId = $locked->customer_id ? (int) $locked->customer_id : null;
            $locked->update($attributes);

            $paymentGuard = $this->syncService->resolvePaymentLedgerGuard();
            if ($paymentGuard !== null && $paymentGuard->hasPaymentsForOrder((int) $locked->id)) {
                $paymentGuard->syncOrderPaymentSummaryById((int) $locked->id);
                $locked = $locked->fresh();
            }
            if ($items !== null && ! $isStockLocked) {
                $this->syncService->syncItems($locked, $items);
            }

            $inventoryReservation = $this->syncService->resolveInventoryReservation();
            if ($inventoryReservation !== null) {
                if ($nextStatus === OrderStatus::Cancelled->value || $nextStatus === OrderStatus::Draft->value) {
                    $inventoryReservation->releaseReservation((int) $locked->id, $userId);
                } elseif ($nextStatus === OrderStatus::Completed->value && $previousStatus !== OrderStatus::Completed->value) {
                    $inventoryReservation->completeReservation((int) $locked->id, $userId);
                } elseif (
                    $nextStatus !== OrderStatus::Completed->value
                    && ($items !== null || $previousStatus === OrderStatus::Draft->value)
                    && ! $isStockLocked
                ) {
                    $inventoryReservation->syncReservation((int) $locked->id, $userId);
                }
            }

            $this->syncService->syncAttachments($locked, $data);

            $currentCustomerId = $locked->customer_id ? (int) $locked->customer_id : null;
            $this->syncService->refreshCustomerLastOrder($currentCustomerId);
            if ($previousCustomerId !== null && $previousCustomerId !== $currentCustomerId) {
                $this->syncService->refreshCustomerLastOrder($previousCustomerId);
            }

            if ($nextStatus === OrderStatus::Completed->value && $previousStatus !== OrderStatus::Completed->value) {
                $shouldDispatchCompleted = true;
            }

            $fresh = $locked->fresh($this->detailRelations());
            $this->hydrateDeliveryContext([$fresh]);

            return $fresh;
        });

        if ($shouldDispatchCompleted) {
            OrderCompleted::dispatch(
                (int) $updated->id,
                (string) $updated->order_code,
                (string) ($updated->order_type ?: OrderType::OneTime->value),
                $updated->customer_id ? (int) $updated->customer_id : null,
                $userId,
            );
        }

        return $updated;
    }

    /**
     * CHỨC NĂNG: Cập nhật nhanh trạng thái đơn hàng hoặc thanh toán (bỏ qua khóa edit nội dung).
     *
     * @param  array<string, mixed>  $data
     */
    public function updateStatus(Order $order, array $data, ?int $userId = null): Order
    {
        if (array_key_exists('is_urgent', $data) && (string) $order->status === OrderStatus::Completed->value) {
            throw ValidationException::withMessages([
                'is_urgent' => ['Đơn hàng đã Hoàn thành, không thể thay đổi cờ đơn gấp.'],
            ]);
        }

        return $this->update($order, $data, $userId, true);
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đồng bộ riêng danh sách tệp đính kèm đơn hàng (cho phép thêm cả khi đơn đã hoàn thành).
     * =====================================================================
     *
     * INPUT: Order $order, array<string, mixed> $data, ?int $userId.
     * OUTPUT: Order đã làm mới quan hệ `attachments`.
     * SIDE EFFECT: Cập nhật `updated_by` và đồng bộ `media_asset_usages` ở slot `order.attachments`.
     * EXCEPTION/TRANSACTION: Chạy trong `DB::transaction` với khóa `lockForUpdate()`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $data
     */
    public function updateAttachments(Order $order, array $data, ?int $userId = null): Order
    {
        return DB::transaction(function () use ($order, $data, $userId): Order {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $locked->update([
                'updated_by' => $userId,
            ]);

            $this->syncService->syncAttachments($locked, [
                'attachment_media_ids' => $data['attachment_media_ids'] ?? [],
            ]);

            $fresh = $locked->fresh($this->detailRelations());
            $this->hydrateDeliveryContext([$fresh]);

            return $fresh;
        });
    }

    /**
     * CHỨC NĂNG: Chặn xóa đơn hàng trên toàn hệ thống để bảo toàn lịch sử giao dịch.
     * EXCEPTION/TRANSACTION: Luôn ném `ValidationException` (422).
     */
    public function delete(Order $order): void
    {
        throw ValidationException::withMessages([
            'order' => ['Chức năng xóa đơn hàng đã bị vô hiệu hóa để đảm bảo toàn vẹn dữ liệu.'],
        ]);
    }
}
