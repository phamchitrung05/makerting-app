<?php

namespace Modules\Inventory\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Identity\Models\User;
use Modules\Inventory\Enums\InventoryMovementType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho sổ cái `inventory_movements`.
 * =====================================================================
 */
class InventoryMovement extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'inventory_movements';

    protected $fillable = [
        'inventory_item_id',
        'type',
        'qty_delta',
        'on_hand_after',
        'reserved_after',
        'available_after',
        'reference_type',
        'reference_id',
        'note',
        'created_by',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'inventory_item_id' => 'integer',
            'qty_delta'         => 'integer',
            'on_hand_after'     => 'integer',
            'reserved_after'    => 'integer',
            'available_after'   => 'integer',
            'reference_id'      => 'integer',
            'created_by'        => 'integer',
            'created_at'        => 'datetime',
        ];
    }

    public function typeEnum(): InventoryMovementType
    {
        return InventoryMovementType::tryFrom((string) $this->type) ?? InventoryMovementType::Adjustment;
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(InventoryItem::class, 'inventory_item_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
