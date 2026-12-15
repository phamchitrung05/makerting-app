<?php

namespace Modules\Order\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAssetUsage;
use Modules\Order\Contracts\ConsignmentStockGuardContract;
use Modules\Order\Enums\OrderPaymentMethod;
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
            'shipping_method'        => $this->shipping_method ?: 'express',
            'shipping_tracking_code' => $this->shipping_tracking_code,
            'subtotal'             => (float) $this->subtotal,
            'discount_amount'      => (float) $this->discount_amount,
            'shipping_fee'         => (float) $this->shipping_fee,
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
}
