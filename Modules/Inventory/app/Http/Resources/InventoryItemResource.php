<?php

namespace Modules\Inventory\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Inventory\Models\InventoryItem;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: API Resource chuẩn hóa thông tin tồn kho SKU trả về Admin SPA.
 * =====================================================================
 *
 * @mixin InventoryItem
 */
class InventoryItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $status = $this->resource->stockStatus();

        return [
            'id'                  => (int) $this->id,
            'item_key'            => $this->item_key,
            'product_id'          => (int) $this->product_id,
            'product_variant_id'  => $this->product_variant_id ? (int) $this->product_variant_id : null,
            'sku'                 => $this->sku,
            'product_name'        => $this->product_name,
            'variant_name'        => $this->variant_name,
            'unit'                => (string) ($this->unit ?: 'cái'),
            'on_hand_qty'         => (int) $this->on_hand_qty,
            'reserved_qty'        => (int) $this->reserved_qty,
            'available_qty'       => (int) $this->available_qty,
            'low_stock_threshold' => (int) $this->low_stock_threshold,
            'status'              => $status->value,
            'status_label'        => $status->label(),
            'status_color'        => $status->color(),
            'status_icon'         => $status->icon(),
            'note'                => $this->note,
            'updated_at'          => $this->updated_at?->toIso8601String(),
        ];
    }
}
