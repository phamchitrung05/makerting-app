<?php

namespace Modules\Shipping\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Shipping\Models\ShippingMethodConfig;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa bản ghi phương thức vận chuyển (`ShippingMethodConfig`).
 * =====================================================================
 *
 * @mixin ShippingMethodConfig
 */
class ShippingMethodResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển model `ShippingMethodConfig` sang JSON chuẩn cho Admin SPA.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $group = $this->groupEnum();

        return [
            'id'              => (int) $this->id,
            'code'            => (string) $this->code,
            'value'           => (string) $this->code,
            'name'            => (string) $this->name,
            'label'           => (string) $this->name,
            'group_type'      => (string) $this->group_type,
            'group_label'     => $group->label(),
            'color'           => $group->color(),
            'icon'            => $group->icon(),
            'default_fee'     => (float) $this->default_fee,
            'requires_driver' => (bool) $this->requires_driver,
            'note'            => $this->note,
            'is_active'       => (bool) $this->is_active,
            'sort_order'      => (int) $this->sort_order,
            'created_by'      => $this->created_by ? (int) $this->created_by : null,
            'updated_by'      => $this->updated_by ? (int) $this->updated_by : null,
            'created_at'      => $this->created_at?->toIso8601String(),
            'updated_at'      => $this->updated_at?->toIso8601String(),
        ];
    }
}
