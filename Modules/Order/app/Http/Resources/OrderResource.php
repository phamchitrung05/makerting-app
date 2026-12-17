<?php

namespace Modules\Order\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;
use Modules\Core\Contracts\ShippingDirectoryContract;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Contracts\ConsignmentStockGuardContract;
use Modules\Order\Contracts\OrderDeliveryWorkflowContract;
use Modules\Order\Enums\OrderPaymentMethod;
use Modules\Order\Enums\OrderStatus;
use Modules\Order\Enums\OrderType;
use Modules\Order\Models\Order;
use Modules\Order\Models\OrderItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu `Order` + `items` trả về API Admin.
 * =====================================================================
 *
 * @mixin Order
 */
class OrderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->resource->statusEnum();
        $paymentStatusEnum = $this->resource->paymentStatusEnum();
        $sourceEnum = $this->resource->sourceEnum();
        $orderTypeEnum = $this->resource->orderTypeEnum();
        $paymentMethodEnum = $this->payment_method ? OrderPaymentMethod::tryFrom((string) $this->payment_method) : null;

        $consignmentLocked = false;
        $consignmentDispatched = false;
        if (
            $orderTypeEnum === OrderType::Consignment
            && interface_exists(ConsignmentStockGuardContract::class)
            && app()->bound(ConsignmentStockGuardContract::class)
        ) {
            /** @var ConsignmentStockGuardContract $stockGuard */
            $stockGuard = app(ConsignmentStockGuardContract::class);
            $consignmentLocked = $stockGuard->hasStockForOrder((int) $this->id);
            $consignmentDispatched = $consignmentLocked && $stockGuard->hasDispatchedStockForOrder((int) $this->id);
        }

        $items = $this->resource->relationLoaded('items')
            ? $this->items
            : $this->items()->get();

        $itemRows = $items->map(static fn (OrderItem $item): array => [
            'id'                  => (int) $item->id,
            'product_id'          => $item->product_id ? (int) $item->product_id : null,
            'product_variant_id'  => $item->product_variant_id ? (int) $item->product_variant_id : null,
            'product_name'        => $item->product_name,
            'variant_name'        => $item->variant_name,
            'sku'                 => $item->sku,
            'unit'                => (string) ($item->unit ?: 'cái'),
            'quantity'            => (int) $item->quantity,
            'unit_price'          => (float) $item->unit_price,
            'line_total'          => (float) $item->line_total,
            'specifications_note' => $item->specifications_note,
            'sort_order'          => (int) $item->sort_order,
        ])->values()->all();

        $totalQty = array_sum(array_map(static fn (array $r): int => (int) $r['quantity'], $itemRows));
        $remaining = max(0, round((float) $this->total_amount - (float) $this->paid_amount, 2));
        $deliverySummary = $this->resolveDeliverySummary($statusEnum, $consignmentLocked, $consignmentDispatched);

        $attachmentUsages = $this->resource->relationLoaded('attachmentUsages')
            ? $this->attachmentUsages
            : (class_exists(MediaAssetUsage::class)
                ? $this->attachmentUsages()->with('mediaAsset.media')->get()
                : collect());

        $attachmentItems = $attachmentUsages
            ->map(static function ($usage): ?array {
                $asset = $usage?->mediaAsset;
                if (! $asset) {
                    return null;
                }
                $dto = MediaItemDto::fromModel($asset);

                return [
                    'id'        => (int) $asset->id,
                    'title'     => $asset->title,
                    'kind'      => $asset->kind,
                    'mime'      => $dto->mime,
                    'size'      => $dto->size,
                    'url'       => $dto->url,
                    'thumb_url' => $dto->conversions['thumb'] ?? $dto->url,
                ];
            })
            ->filter()
            ->values();

        $customer = $this->resource->relationLoaded('customer')
            ? $this->customer
            : $this->customer()->first();

        $shippingMethodCode = (string) ($this->shipping_method ?: 'express');
        $shippingMethodName = $this->resource->resolvedShippingMethodName;
        if (
            $shippingMethodName === null
            && interface_exists(ShippingDirectoryContract::class)
            && app()->bound(ShippingDirectoryContract::class)
        ) {
            /** @var ShippingDirectoryContract $shippingDirectory */
            $shippingDirectory = app(ShippingDirectoryContract::class);
            $methodSnap = $shippingDirectory->resolveMethodSnapshot(
                $this->shipping_method_id ? (int) $this->shipping_method_id : null,
                $shippingMethodCode,
            );
            $shippingMethodName = $methodSnap['name'] ?? null;
        }

        return [
            'id'                   => (int) $this->id,
            'order_code'           => $this->order_code,
            'customer_id'          => $this->customer_id ? (int) $this->customer_id : null,
            'conversation_id'      => $this->conversation_id ? (int) $this->conversation_id : null,
            'customer'             => $customer ? [
                'id'         => (int) $customer->id,
                'name'       => $customer->name,
                'phone'      => (string) ($customer->phone ?? ''),
                'address'    => $customer->address,
                'note'       => $customer->note,
                'is_active'  => (bool) $customer->is_active,
                'last_order' => $customer->last_order?->toIso8601String(),
            ] : null,
            'customer_name'        => $customer?->name,
            'customer_phone'       => $customer?->phone,
            'customer_address'     => $customer?->address,
            'status'               => $statusEnum->value,
            'status_label'         => $statusEnum->label(),
            'status_color'         => $statusEnum->color(),
            'status_icon'          => $statusEnum->icon(),
            'payment_status'       => $paymentStatusEnum->value,
            'payment_status_label' => $paymentStatusEnum->label(),
            'payment_status_color' => $paymentStatusEnum->color(),
            'payment_method'       => $this->payment_method,
            'payment_method_label' => $paymentMethodEnum?->label(),
            'source'               => $sourceEnum->value,
            'source_label'         => $sourceEnum->label(),
            'source_color'         => $sourceEnum->color(),
            'order_type'           => $orderTypeEnum->value,
            'order_type_label'     => $orderTypeEnum->label(),
            'order_type_color'     => $orderTypeEnum->color(),
            'order_type_icon'      => $orderTypeEnum->icon(),
            'consignment_stock_locked'     => $consignmentLocked,
            'consignment_stock_dispatched' => $consignmentDispatched,
            'delivery_type'          => $this->delivery_type ?: 'one_time',
            'delivery_status'        => $deliverySummary['status'],
            'delivery_status_label'  => $deliverySummary['label'],
            'delivery_status_color'  => $deliverySummary['color'],
            'shipping_method'        => $shippingMethodCode,
            'shipping_method_id'     => $this->shipping_method_id ? (int) $this->shipping_method_id : null,
            'shipping_method_name'   => $shippingMethodName,
            'shipping_driver_id'     => $this->shipping_driver_id ? (int) $this->shipping_driver_id : null,
            'driver_name'            => $this->driver_name,
            'driver_phone'           => $this->driver_phone,
            'driver_vehicle_plate'   => $this->driver_vehicle_plate,
            'shipping_tracking_code' => $this->shipping_tracking_code,
            'subtotal'             => (float) $this->subtotal,
            'discount_amount'      => (float) $this->discount_amount,
            'shipping_fee'         => (float) $this->shipping_fee,
            'service_fee'          => (float) ($this->service_fee ?? 0),
            'total_amount'         => (float) $this->total_amount,
            'paid_amount'          => (float) $this->paid_amount,
            'remaining_amount'     => $remaining,
            'items_count'          => count($itemRows),
            'total_quantity'       => $totalQty,
            'items'                => $itemRows,
            'attachment_media_ids' => $attachmentItems->pluck('id')->values()->all(),
            'attachments'          => $attachmentItems->values()->all(),
            'expected_delivery_at' => $this->expected_delivery_at?->toIso8601String(),
            'confirmed_at'         => $this->confirmed_at?->toIso8601String(),
            'completed_at'         => $this->completed_at?->toIso8601String(),
            'cancelled_at'         => $this->cancelled_at?->toIso8601String(),
            'cancel_reason'        => $this->cancel_reason,
            'note'                 => $this->note,
            'internal_note'        => $this->internal_note,
            'created_at'           => $this->created_at?->toIso8601String(),
            'updated_at'           => $this->updated_at?->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Tổng hợp trạng thái giao hàng từ danh sách phiếu xuất/giao (`shipments`) hoặc trạng thái đơn.
     * INPUT: OrderStatus $statusEnum, bool $consignmentLocked, bool $consignmentDispatched.
     * OUTPUT: array{status: string, label: string, color: string}.
     */
    private function resolveDeliverySummary(OrderStatus $statusEnum, bool $consignmentLocked, bool $consignmentDispatched): array
    {
        /** @var Collection<int, string> $statuses */
        $statuses = collect();

        if (is_array($this->resource->resolvedShipmentStatuses)) {
            $statuses = collect($this->resource->resolvedShipmentStatuses)->map(static fn ($v): string => (string) $v);
        } elseif (interface_exists(OrderDeliveryWorkflowContract::class) && app()->bound(OrderDeliveryWorkflowContract::class)) {
            /** @var OrderDeliveryWorkflowContract $deliveryWorkflow */
            $deliveryWorkflow = app(OrderDeliveryWorkflowContract::class);
            $grouped = $deliveryWorkflow->activeShipmentStatusesByOrderIds([(int) $this->id]);
            $statuses = collect($grouped[(int) $this->id] ?? [])->map(static fn ($v): string => (string) $v);
        }

        if ($statuses->isNotEmpty()) {

            if ($statuses->contains('shipping')) {
                return ['status' => 'shipping', 'label' => 'Đang vận chuyển', 'color' => 'info'];
            }
            if ($statuses->every(static fn (string $s): bool => $s === 'delivered')) {
                return ['status' => 'delivered', 'label' => 'Đã giao hàng', 'color' => 'success'];
            }
            if ($statuses->contains('delivered')) {
                return ['status' => 'partial', 'label' => 'Giao một phần', 'color' => 'info'];
            }
            if ($statuses->contains('dispatched')) {
                return ['status' => 'dispatched', 'label' => 'Đã xuất kho', 'color' => 'primary'];
            }
            if ($statuses->every(static fn (string $s): bool => $s === 'returned')) {
                return ['status' => 'returned', 'label' => 'Hoàn hàng', 'color' => 'secondary'];
            }

            return ['status' => 'pending', 'label' => 'Chờ xuất kho', 'color' => 'warning'];
        }

        return match ($statusEnum) {
            OrderStatus::Completed => $consignmentLocked
                ? ($consignmentDispatched
                    ? ['status' => 'dispatched', 'label' => 'Đã xuất ký gửi', 'color' => 'primary']
                    : ['status' => 'awaiting_dispatch', 'label' => 'Đã nhập kho ký gửi', 'color' => 'primary'])
                : ['status' => 'not_delivered', 'label' => 'Chưa giao hàng', 'color' => 'secondary'],
            OrderStatus::Cancelled => ['status' => 'cancelled', 'label' => 'Đã hủy', 'color' => 'error'],
            default                => ['status' => 'not_delivered', 'label' => 'Chưa giao hàng', 'color' => 'secondary'],
        };
    }
}
