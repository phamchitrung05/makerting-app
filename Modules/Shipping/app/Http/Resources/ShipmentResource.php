<?php

namespace Modules\Shipping\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Media\DTOs\MediaItemDto;
use Modules\Media\Models\MediaAssetUsage;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa thông tin phiếu giao hàng (`Shipment`).
 * =====================================================================
 *
 * Trả đầy đủ thông tin phiếu giao, metadata Enum (`status_*`, `shipment_type_*`,
 * `shipping_method_*`), cờ `is_stock_deducted`, tổng số lượng, danh sách dòng hàng
 * và mảng ảnh chứng từ `proofs` / `proof_media_ids`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): chuẩn hóa JSON phản hồi cho UI & API.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `Shipment`.
 * - OUTPUT: Mảng JSON chuẩn xác cho danh sách & chi tiết phiếu giao.
 * =====================================================================
 */
class ShipmentResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển model `Shipment` sang mảng JSON cho Admin SPA.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->statusEnum();
        $typeEnum = $this->typeEnum();
        $methodEnum = $this->methodEnum();
        $methodConfig = $this->shipping_method_id
            ? ($this->resource->relationLoaded('shippingMethodConfig')
                ? $this->shippingMethodConfig
                : $this->shippingMethodConfig()->first())
            : null;
        $methodGroupEnum = $methodConfig?->groupEnum() ?? $methodEnum;
        $shippingMethodCode = (string) ($this->shipping_method ?: ($methodConfig?->code ?? $methodEnum->value));
        $shippingMethodLabel = $methodConfig?->name ?? $methodEnum->label();

        $itemsCollection = $this->relationLoaded('items') ? $this->items : collect();
        $totalQuantity = (int) $itemsCollection->sum('quantity');

        $proofUsages = $this->resource->relationLoaded('proofUsages')
            ? $this->proofUsages
            : (class_exists(MediaAssetUsage::class)
                ? $this->proofUsages()->with('mediaAsset.media')->get()
                : collect());

        $proofItems = $proofUsages
            ->map(function ($usage) {
                $asset = $usage?->mediaAsset;
                if (! $asset) {
                    return null;
                }

                return MediaItemDto::fromModel($asset)->toArray();
            })
            ->filter()
            ->values();

        return [
            'id'                     => $this->id,
            'shipment_code'          => $this->shipment_code,
            'shipment_type'          => $typeEnum->value,
            'shipment_type_label'    => $typeEnum->label(),
            'shipment_type_color'    => $typeEnum->color(),
            'shipment_type_icon'     => $typeEnum->icon(),
            'customer_id'            => $this->customer_id,
            'customer_name'          => $this->whenLoaded('customer', fn () => $this->customer?->name),
            'customer_phone'         => $this->whenLoaded('customer', fn () => $this->customer?->phone),
            'order_id'               => $this->order_id,
            'order_code'             => $this->whenLoaded('order', fn () => $this->order?->order_code),
            'shipping_method'        => $shippingMethodCode,
            'shipping_method_id'     => $this->shipping_method_id ? (int) $this->shipping_method_id : null,
            'shipping_method_label'  => $shippingMethodLabel,
            'shipping_method_color'  => $methodGroupEnum->color(),
            'shipping_method_icon'   => $methodGroupEnum->icon(),
            'shipping_driver_id'     => $this->shipping_driver_id ? (int) $this->shipping_driver_id : null,
            'driver_name'            => $this->driver_name,
            'driver_phone'           => $this->driver_phone,
            'driver_vehicle_plate'   => $this->driver_vehicle_plate,
            'carrier_name'           => $this->carrier_name,
            'tracking_code'          => $this->tracking_code,
            'recipient_name'         => $this->recipient_name,
            'recipient_phone'        => $this->recipient_phone,
            'shipping_address'       => $this->shipping_address,
            'shipping_fee'           => (float) $this->shipping_fee,
            'status'                 => $statusEnum->value,
            'status_label'           => $statusEnum->label(),
            'status_color'           => $statusEnum->color(),
            'status_icon'            => $statusEnum->icon(),
            'is_stock_deducted'      => (bool) $this->is_stock_deducted,
            'items_count'            => $itemsCollection->count(),
            'total_quantity'         => $totalQuantity,
            'items'                  => ShipmentItemResource::collection($this->whenLoaded('items')),
            'proof_media_ids'        => $proofItems->pluck('id')->values()->all(),
            'proofs'                 => $proofItems->values()->all(),
            'expected_at'            => $this->expected_at?->toIso8601String(),
            'dispatched_at'          => $this->dispatched_at?->toIso8601String(),
            'delivered_at'           => $this->delivered_at?->toIso8601String(),
            'returned_at'            => $this->returned_at?->toIso8601String(),
            'cancelled_at'           => $this->cancelled_at?->toIso8601String(),
            'note'                   => $this->note,
            'created_by'             => $this->created_by,
            'creator_name'           => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'updated_by'             => $this->updated_by,
            'created_at'             => $this->created_at?->toIso8601String(),
            'updated_at'             => $this->updated_at?->toIso8601String(),
        ];
    }
}
