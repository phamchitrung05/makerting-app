<?php

namespace Modules\Order\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `order_debt_alerts` trong module Order.
 * =====================================================================
 *
 * Lưu trạng thái đã báo nợ cho chủ shop của từng đơn hàng (mỗi đơn tối đa 1 dòng,
 * cập nhật lại nếu lần gửi trước thất bại và được báo lại).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): khai báo kiểu dữ liệu chuẩn cho số tiền, khóa và mốc thời gian.
 * - order(): quan hệ N-1 tới `Order`.
 * =====================================================================
 */
class OrderDebtAlert extends Model
{
    protected $table = 'order_debt_alerts';

    protected $fillable = [
        'order_id',
        'remaining_amount',
        'delivered_at',
        'message_id',
        'alerted_at',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast chuẩn cho số tiền, khóa ngoại và mốc thời gian.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: array<string, string>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'order_id'         => 'integer',
            'remaining_amount' => 'float',
            'delivered_at'     => 'datetime',
            'message_id'       => 'integer',
            'alerted_at'       => 'datetime',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Đơn hàng gắn với bản ghi báo nợ này.
     * =====================================================================
     * INPUT : Không có.
     * OUTPUT: BelongsTo<Order, OrderDebtAlert>.
     * SIDE EFFECT: Không có.
     * =====================================================================
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }
}
