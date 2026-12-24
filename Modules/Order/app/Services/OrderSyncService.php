<?php

namespace Modules\Order\Services;

use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Customer\Models\Customer;
use Modules\Media\Contracts\MediaUsageServiceContract;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Contracts\ConsignmentStockGuardContract;
use Modules\Order\Contracts\InventoryOrderReservationContract;
use Modules\Order\Contracts\PaymentLedgerGuardContract;
use Modules\Order\Enums\OrderSource;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service đồng bộ dữ liệu liên kết và guard cho `OrderService`.
 * =====================================================================
 *
 * Đảm nhận đồng bộ `Customer` liên kết (`resolveOrCreateCustomerId`, `refreshCustomerLastOrder`),
 * đồng bộ `order_items`, đính kèm `MediaAsset`, tính mốc vòng đời trạng thái và
 * resolve các contract bảo vệ liên module (`ConsignmentStockGuardContract`, `PaymentLedgerGuardContract`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - extractUpdatableAttributes(): ánh xạ field cập nhật cho `Order`.
 * - resolveOrCreateCustomerId() / refreshCustomerLastOrder(): đồng bộ khách hàng.
 * - syncItems() / syncAttachments() / resolveLifecycleTimestamps(): đồng bộ dữ liệu phụ thuộc.
 * - resolveConsignmentGuard() / resolvePaymentLedgerGuard(): resolve contract tùy chọn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Dữ liệu request, instance `Order` đang khóa ghi và `OrderPricingService`.
 * - OUTPUT: Mảng attributes chuẩn hóa, guard contract hoặc kết quả ghi DB trong transaction caller.
 * =====================================================================
 */
class OrderSyncService
{
    public function __construct(
        private readonly OrderPricingService $pricingService = new OrderPricingService(),
        private readonly ?ConsignmentStockGuardContract $consignmentGuard = null,
    ) {}

    /**
     * CHỨC NĂNG: Tìm hoặc tạo mới khách hàng CRM khi tạo đơn hàng nếu `create_customer`/tên khách được gửi kèm.
     * INPUT: array<string, mixed> $data, ?Carbon $lastOrderAt. OUTPUT: ?int.
     * SIDE EFFECT: Có thể INSERT vào `customers` nếu `create_customer` hoặc có `customer_name`.
     *
     * @param  array<string, mixed>  $data
     */
    public function resolveOrCreateCustomerId(array $data, ?Carbon $lastOrderAt = null): ?int
    {
        $customerId = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
        if (
            $customerId === null
            && class_exists(Customer::class)
            && (! empty($data['create_customer']) || trim((string) ($data['customer_name'] ?? '')) !== '')
        ) {
            $newCustomer = Customer::query()->create([
                'name'       => trim((string) ($data['customer_name'] ?? '')),
                'brand_name' => $this->nullableTrim($data['customer_brand_name'] ?? null),
                'phone'      => trim((string) ($data['customer_phone'] ?? '')),
                'address'    => $this->nullableTrim($data['customer_address'] ?? null),
                'note'       => $this->nullableTrim($data['customer_note'] ?? null),
                'is_active'  => true,
                'last_order' => $lastOrderAt ?? now(),
            ]);

            return (int) $newCustomer->id;
        }

        return $customerId;
    }

    /**
     * CHỨC NĂNG: Ánh xạ các field được gửi lên khi cập nhật `Order` và tự tạo khách mới nếu yêu cầu.
     * INPUT: Order $locked, array<string, mixed> $data, string $nextStatus, string $nextPaymentStatus, float $total.
     * OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $data
     */
    public function extractUpdatableAttributes(
        Order $locked,
        array $data,
        string $nextStatus,
        string $nextPaymentStatus,
        float $total,
    ): array {
        $attributes = [];

        if (array_key_exists('customer_id', $data)) {
            $attributes['customer_id'] = ! empty($data['customer_id']) ? (int) $data['customer_id'] : null;
        }
        if (empty($attributes['customer_id'] ?? $locked->customer_id) && ! empty($data['create_customer'])) {
            $attributes['customer_id'] = $this->resolveOrCreateCustomerId($data, $locked->created_at ?? now());
        }

        foreach (['conversation_id' => 'int', 'status' => 'raw', 'payment_status' => 'raw'] as $key => $mode) {
            if (array_key_exists($key, $data)) {
                $attributes[$key] = $mode === 'int'
                    ? (! empty($data[$key]) ? (int) $data[$key] : null)
                    : ($key === 'status' ? $nextStatus : $nextPaymentStatus);
            }
        }

        if (array_key_exists('payment_method', $data)) {
            $attributes['payment_method'] = $this->nullableTrim($data['payment_method']);
        }
        if (array_key_exists('source', $data)) {
            $attributes['source'] = (string) ($data['source'] ?: OrderSource::Admin->value);
        }
        if (array_key_exists('order_type', $data)) {
            $attributes['order_type'] = (string) ($data['order_type'] ?: OrderType::OneTime->value);
        }
        if (array_key_exists('is_urgent', $data)) {
            $attributes['is_urgent'] = (bool) $data['is_urgent'];
        }
        if (array_key_exists('delivery_type', $data)) {
            $attributes['delivery_type'] = $this->nullableTrim($data['delivery_type']) ?? 'one_time';
        } elseif (array_key_exists('order_type', $data)) {
            $attributes['delivery_type'] = $attributes['order_type'] === OrderType::Consignment->value ? 'multiple' : 'one_time';
        }
        $attributes = array_merge($attributes, $this->resolveShippingAttributes($data, $locked));
        if (array_key_exists('shipping_tracking_code', $data)) {
            $attributes['shipping_tracking_code'] = $this->nullableTrim($data['shipping_tracking_code']);
        }
        if (array_key_exists('paid_amount', $data) || array_key_exists('payment_status', $data)) {
            $attributes['paid_amount'] = $this->pricingService->resolvePaidAmount($data, $nextPaymentStatus, $total, (float) $locked->paid_amount);
        }
        if (array_key_exists('expected_delivery_at', $data)) {
            $attributes['expected_delivery_at'] = ! empty($data['expected_delivery_at'])
                ? Carbon::parse((string) $data['expected_delivery_at'])
                : null;
        }
        foreach (['cancel_reason', 'note', 'internal_note'] as $textField) {
            if (array_key_exists($textField, $data)) {
                $attributes[$textField] = $this->nullableTrim($data[$textField]);
            }
        }

        return $attributes;
    }

    /**
     * CHỨC NĂNG: Đồng bộ danh sách `order_items` cho đơn hàng trong transaction caller.
     *
     * @param  array<int, array<string, mixed>>  $items
     */
    public function syncItems(Order $order, array $items): void
    {
        $mediaAvailable = class_exists(MediaAssetUsage::class)
            && interface_exists(MediaUsageServiceContract::class)
            && app()->bound(MediaUsageServiceContract::class);

        $oldItemIds = $order->items()->pluck('id')->all();
        if ($mediaAvailable && $oldItemIds !== []) {
            MediaAssetUsage::query()
                ->where('linkable_type', (new OrderItem())->getMorphClass())
                ->whereIn('linkable_id', $oldItemIds)
                ->where('slot', 'order_item.attachments')
                ->delete();
        }

        $order->items()->delete();
        if ($items === []) {
            return;
        }

        foreach ($items as $itemRow) {
            $attachmentIds = $itemRow['attachment_media_ids'] ?? null;
            /** @var OrderItem $createdItem */
            $createdItem = $order->items()->create(Arr::except($itemRow, ['attachment_media_ids']));

            if ($mediaAvailable && is_array($attachmentIds) && $attachmentIds !== []) {
                $cleanIds = array_values(array_unique(array_filter(
                    array_map('intval', $attachmentIds),
                    static fn (int $id): bool => $id > 0,
                )));
                if ($cleanIds !== []) {
                    $createdItem->syncMedia($cleanIds, 'attachments');
                }
            }
        }
    }

    /**
     * CHỨC NĂNG: Ghi nhận các mốc thời gian xác nhận / hoàn thành / hủy đơn.
     *
     * @return array<string, mixed>
     */
    public function resolveLifecycleTimestamps(?Order $existing, string $nextStatus): array
    {
        $now = now();
        $result = [];

        if (
            in_array($nextStatus, [OrderStatus::Processing->value, OrderStatus::Completed->value], true)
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

    /** CHỨC NĂNG: Tính lại mốc `customers.last_order` theo đơn hàng mới nhất còn hiệu lực. */
    public function refreshCustomerLastOrder(?int $customerId): void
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
     *
     * @param  array<string, mixed>  $data
     */
    public function syncAttachments(Order $order, array $data): void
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

    /** CHỨC NĂNG: Lấy instance `ConsignmentStockGuardContract` nếu module kho ký gửi đang bật. */
    public function resolveConsignmentGuard(): ?ConsignmentStockGuardContract
    {
        if ($this->consignmentGuard !== null) {
            return $this->consignmentGuard;
        }

        if (interface_exists(ConsignmentStockGuardContract::class) && app()->bound(ConsignmentStockGuardContract::class)) {
            return app(ConsignmentStockGuardContract::class);
        }

        return null;
    }

    /** CHỨC NĂNG: Lấy instance `PaymentLedgerGuardContract` nếu module Payment đang bật. */
    public function resolvePaymentLedgerGuard(): ?PaymentLedgerGuardContract
    {
        if (interface_exists(PaymentLedgerGuardContract::class) && app()->bound(PaymentLedgerGuardContract::class)) {
            return app(PaymentLedgerGuardContract::class);
        }

        return null;
    }

    /** CHỨC NĂNG: Lấy instance `InventoryOrderReservationContract` nếu module Tồn kho đang bật. */
    public function resolveInventoryReservation(): ?InventoryOrderReservationContract
    {
        if (interface_exists(InventoryOrderReservationContract::class) && app()->bound(InventoryOrderReservationContract::class)) {
            return app(InventoryOrderReservationContract::class);
        }

        return null;
    }

    /** CHỨC NĂNG: Lấy instance `ShippingDirectoryContract` nếu module Shipping đang bật. */
    public function resolveShippingDirectory(): ?ShippingDirectoryContract
    {
        if (interface_exists(ShippingDirectoryContract::class) && app()->bound(ShippingDirectoryContract::class)) {
            return app(ShippingDirectoryContract::class);
        }

        return null;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa trường phương thức vận chuyển & snapshot tài xế từ `ShippingDirectoryContract`.
     * INPUT: array<string, mixed> $data, ?Order $existing.
     * OUTPUT: array<string, mixed>.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function resolveShippingAttributes(array $data, ?Order $existing = null): array
    {
        $directory = $this->resolveShippingDirectory();
        $attributes = [];

        if ($existing === null) {
            $reqMethodId = ! empty($data['shipping_method_id']) ? (int) $data['shipping_method_id'] : null;
            $reqMethodCode = $this->nullableTrim($data['shipping_method'] ?? null);
            if ($reqMethodId === null && $reqMethodCode === null) {
                $reqMethodCode = 'pickup';
            }

            $methodSnapshot = $directory?->resolveMethodSnapshot($reqMethodId, $reqMethodCode);
            $attributes['shipping_method'] = $methodSnapshot['shipping_method'] ?? ($reqMethodCode ?: 'pickup');
            $attributes['shipping_method_id'] = $methodSnapshot !== null
                ? $methodSnapshot['shipping_method_id']
                : $reqMethodId;

            $reqDriverId = ! empty($data['shipping_driver_id']) ? (int) $data['shipping_driver_id'] : null;
            $driverSnapshot = $reqDriverId !== null ? $directory?->resolveDriverSnapshot($reqDriverId) : null;

            if ($driverSnapshot !== null) {
                return array_merge($attributes, $driverSnapshot);
            }

            return array_merge($attributes, [
                'shipping_driver_id'   => $reqDriverId,
                'driver_name'          => $this->nullableTrim($data['driver_name'] ?? null),
                'driver_phone'         => $this->nullableTrim($data['driver_phone'] ?? null),
                'driver_vehicle_plate' => $this->nullableTrim($data['driver_vehicle_plate'] ?? null),
            ]);
        }

        if (array_key_exists('shipping_method_id', $data) || array_key_exists('shipping_method', $data)) {
            $reqMethodId = ! empty($data['shipping_method_id']) ? (int) $data['shipping_method_id'] : null;
            $reqMethodCode = array_key_exists('shipping_method', $data) ? $this->nullableTrim($data['shipping_method']) : null;

            if ($reqMethodId === null && $reqMethodCode === null) {
                if (array_key_exists('shipping_method_id', $data)) {
                    $attributes['shipping_method_id'] = null;
                }
                if (array_key_exists('shipping_method', $data)) {
                    $attributes['shipping_method'] = 'pickup';
                }
            } else {
                $methodSnapshot = $directory?->resolveMethodSnapshot($reqMethodId, $reqMethodCode);
                $attributes['shipping_method_id'] = $methodSnapshot !== null
                    ? $methodSnapshot['shipping_method_id']
                    : $reqMethodId;
                $attributes['shipping_method'] = $methodSnapshot['shipping_method']
                    ?? ($reqMethodCode ?: ($existing->shipping_method ?: 'pickup'));
            }
        }

        if (array_key_exists('shipping_driver_id', $data)) {
            $reqDriverId = ! empty($data['shipping_driver_id']) ? (int) $data['shipping_driver_id'] : null;
            $driverSnapshot = $reqDriverId !== null ? $directory?->resolveDriverSnapshot($reqDriverId) : null;

            if ($driverSnapshot !== null) {
                $attributes = array_merge($attributes, $driverSnapshot);
            } else {
                $attributes['shipping_driver_id'] = null;
                $attributes['driver_name'] = $this->nullableTrim($data['driver_name'] ?? null);
                $attributes['driver_phone'] = $this->nullableTrim($data['driver_phone'] ?? null);
                $attributes['driver_vehicle_plate'] = $this->nullableTrim($data['driver_vehicle_plate'] ?? null);
            }
        } else {
            foreach (['driver_name', 'driver_phone', 'driver_vehicle_plate'] as $driverField) {
                if (array_key_exists($driverField, $data)) {
                    $attributes[$driverField] = $this->nullableTrim($data[$driverField]);
                }
            }
        }

        return $attributes;
    }

    /** CHỨC NĂNG: Trim chuỗi đầu vào hoặc trả về `null` nếu rỗng. */
    public function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) ($value ?? ''));

        return $trimmed !== '' ? $trimmed : null;
    }
}
