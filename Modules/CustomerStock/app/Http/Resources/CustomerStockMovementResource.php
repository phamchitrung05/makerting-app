<?php

namespace Modules\CustomerStock\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\CustomerStock\Models\CustomerStockMovement;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa dữ liệu một dòng sổ cái `CustomerStockMovement` sang JSON.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - toArray(Request $request): định dạng payload sổ cái biến động cho UI.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Model `CustomerStockMovement`.
 * - OUTPUT: array<string, mixed>.
 * =====================================================================
 *
 * @mixin CustomerStockMovement
 */
class CustomerStockMovementResource extends JsonResource
{
    /**
     * =====================================================================
     * CHỨC NĂNG: Chuyển đổi `CustomerStockMovement` sang mảng JSON nhất quán.
     * =====================================================================
     *
     * INPUT: Request $request.
     * OUTPUT: array<string, mixed>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function toArray(Request $request): array
    {
        $typeEnum = $this->resource->typeEnum();
        $creator = $this->resource->relationLoaded('creator') ? $this->creator : null;

        return [
            'id'                => (int) $this->id,
            'customer_stock_id' => (int) $this->customer_stock_id,
            'type'              => $typeEnum->value,
            'type_label'        => $typeEnum->label(),
            'type_color'        => $typeEnum->color(),
            'type_icon'         => $typeEnum->icon(),
            'qty_delta'         => (int) $this->qty_delta,
            'balance_after'     => (int) $this->balance_after,
            'reference_type'    => $this->reference_type,
            'reference_id'      => $this->reference_id ? (int) $this->reference_id : null,
            'note'              => $this->note,
            'created_by'        => $this->created_by ? (int) $this->created_by : null,
            'creator_name'      => $creator?->name,
            'created_at'        => $this->created_at?->toIso8601String(),
        ];
    }
}
