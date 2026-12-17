<?php

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Models\InventoryMovement;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa 1 bút toán biến động tồn kho (`InventoryMovement`).
 * =====================================================================
 *
 * @mixin InventoryMovement
 */
class InventoryMovementResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $type = $this->resource->typeEnum();

        return [
            'id'                => (int) $this->id,
            'inventory_item_id' => (int) $this->inventory_item_id,
            'type'              => $type->value,
            'type_label'        => $type->label(),
            'type_color'        => $type->color(),
            'type_icon'         => $type->icon(),
            'qty_delta'         => (int) $this->qty_delta,
            'on_hand_after'     => (int) $this->on_hand_after,
            'reserved_after'    => (int) $this->reserved_after,
            'available_after'   => (int) $this->available_after,
            'reference_type'    => $this->reference_type,
            'reference_id'      => $this->reference_id ? (int) $this->reference_id : null,
            'note'              => $this->note,
            'created_by_name'   => $this->relationLoaded('creator') ? $this->creator?->name : null,
            'created_at'        => $this->created_at?->toIso8601String(),
        ];
    }
}
