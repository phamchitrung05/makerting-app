<?php

namespace Modules\Shipping\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Shipping\Models\ShippingDriver;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa hồ sơ tài xế / nhà xe (`ShippingDriver`).
 * =====================================================================
 *
 * @mixin ShippingDriver
 */
class ShippingDriverResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển model `ShippingDriver` sang JSON chuẩn cho Admin SPA.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        return [
            'id'                   => (int) $this->id,
            'shipping_method_id'   => $this->shipping_method_id ? (int) $this->shipping_method_id : null,
            'shipping_method_code' => $this->whenLoaded('shippingMethod', fn () => $this->shippingMethod?->code),
            'shipping_method_name' => $this->whenLoaded('shippingMethod', fn () => $this->shippingMethod?->name),
            'name'                 => (string) $this->name,
            'phone'                => (string) $this->phone,
            'vehicle_plate'        => $this->vehicle_plate,
            'vehicle_type'         => $this->vehicle_type,
            'note'                 => $this->note,
            'is_active'            => (bool) $this->is_active,
            'created_by'           => $this->created_by ? (int) $this->created_by : null,
            'updated_by'           => $this->updated_by ? (int) $this->updated_by : null,
            'created_at'           => $this->created_at?->toIso8601String(),
            'updated_at'           => $this->updated_at?->toIso8601String(),
        ];
    }
}
