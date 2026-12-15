<?php

namespace Modules\CustomerStock\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\CustomerStock\Enums\CustomerStockMovementType;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho sổ cái `customer_stock_movements`.
 * =====================================================================
 *
 * Lưu lịch sử bất biến mọi lần tăng/giảm tồn kho của từng lô ký gửi kèm
 * số dư sau biến động (`balance_after`), loại chứng từ tham chiếu và người thao tác.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - stock() / creator() / typeEnum(): quan hệ & ánh xạ enum loại biến động.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bản ghi bảng `customer_stock_movements`.
 * - OUTPUT: Model `CustomerStockMovement`.
 * =====================================================================
 */
class CustomerStockMovement extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'customer_stock_movements';

    protected $fillable = [
        'customer_stock_id',
        'type',
        'qty_delta',
        'balance_after',
        'reference_type',
        'reference_id',
        'note',
        'created_by',
        'created_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho biến động số lượng và thời gian.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: array<string, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'customer_stock_id' => 'integer',
            'qty_delta'         => 'integer',
            'balance_after'     => 'integer',
            'reference_id'      => 'integer',
            'created_by'        => 'integer',
            'created_at'        => 'datetime',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Lô hàng ký gửi cha sở hữu dòng sổ cái này.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<CustomerStock, CustomerStockMovement>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function stock(): BelongsTo
    {
        return $this->belongsTo(CustomerStock::class, 'customer_stock_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhân viên thực hiện nghiệp vụ phát sinh biến động.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: BelongsTo<User, CustomerStockMovement>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Helper ánh xạ cột `type` sang `CustomerStockMovementType` an toàn.
     * =====================================================================
     *
     * INPUT: Không có.
     * OUTPUT: CustomerStockMovementType.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function typeEnum(): CustomerStockMovementType
    {
        return CustomerStockMovementType::tryFrom((string) $this->type) ?? CustomerStockMovementType::Adjustment;
    }
}
