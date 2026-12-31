<?php

namespace Modules\Order\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Order\Enums\OrderNoticeStatus;
use Modules\Order\Enums\OrderNoticeType;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `order_customer_notices`.
 * =====================================================================
 *
 * Lưu trữ tin thông báo trạng thái đơn hàng (`completed` / `delivered`) được
 * lên lịch, soạn sẵn nội dung và tệp đính kèm để chờ nhân viên duyệt gửi cho khách.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): định nghĩa kiểu dữ liệu Eloquent cho JSON, mốc thời gian và ID.
 * - order(): quan hệ N-1 tới đơn hàng `Order`.
 * - typeEnum() / statusEnum(): ánh xạ an toàn sang enum nghiệp vụ.
 * =====================================================================
 */
class OrderCustomerNotice extends Model
{
    protected $table = 'order_customer_notices';

    protected $fillable = [
        'order_id',
        'conversation_id',
        'type',
        'status',
        'content',
        'attachments_json',
        'content_key',
        'scheduled_at',
        'prepared_at',
        'auto_send_at',
        'hold_reason',
        'sent_at',
        'sent_by',
        'message_id',
        'skip_reason',
    ];

    /**
     * CHỨC NĂNG: Khai báo kiểu cast cho cột JSON, số nguyên và các mốc thời gian.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'order_id'         => 'integer',
            'conversation_id'  => 'integer',
            'attachments_json' => 'array',
            'scheduled_at'     => 'datetime',
            'prepared_at'      => 'datetime',
            'auto_send_at'     => 'datetime',
            'sent_at'          => 'datetime',
            'sent_by'          => 'integer',
            'message_id'       => 'integer',
        ];
    }

    /**
     * CHỨC NĂNG: Đơn hàng gắn với tin thông báo này.
     * INPUT: không. OUTPUT: BelongsTo<Order, OrderCustomerNotice>.
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    /**
     * CHỨC NĂNG: Đọc enum loại tin thông báo (`completed` | `delivered`) an toàn.
     * INPUT: không. OUTPUT: ?OrderNoticeType.
     */
    public function typeEnum(): ?OrderNoticeType
    {
        return OrderNoticeType::tryFrom((string) $this->type);
    }

    /**
     * CHỨC NĂNG: Đọc enum trạng thái tin thông báo an toàn.
     * INPUT: không. OUTPUT: ?OrderNoticeStatus.
     */
    public function statusEnum(): ?OrderNoticeStatus
    {
        return OrderNoticeStatus::tryFrom((string) $this->status);
    }
}
