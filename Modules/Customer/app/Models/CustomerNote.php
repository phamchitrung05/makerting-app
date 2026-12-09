<?php

namespace Modules\Customer\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model nhật ký chăm sóc khách hàng (`customer_notes`).
 * =====================================================================
 *
 * Lưu ghi chú nội bộ, lịch sử cuộc gọi, gặp mặt hoặc nhắc hẹn chăm sóc
 * gắn với từng khách hàng (`Customer`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): ép kiểu `is_pinned` sang boolean và `user_id`/`customer_id` sang integer.
 * - customer(): quan hệ BelongsTo về `Customer`.
 * - user(): quan hệ BelongsTo về nhân sự tạo ghi chú (`User`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính bảng `customer_notes`.
 * - OUTPUT: Bản ghi nhật ký chăm sóc gắn vào khách hàng.
 * =====================================================================
 */
class CustomerNote extends Model
{
    protected $table = 'customer_notes';

    protected $fillable = [
        'customer_id',
        'user_id',
        'type',
        'content',
        'is_pinned',
    ];

    /**
     * =====================================================================
     * CHỨC NĂNG: Khai báo kiểu cast cho cột `is_pinned` và các khóa ngoại.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: array<string, string>. SIDE EFFECT: không.
     * =====================================================================
     */
    protected function casts(): array
    {
        return [
            'customer_id' => 'integer',
            'user_id'     => 'integer',
            'is_pinned'   => 'boolean',
        ];
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới khách hàng sở hữu ghi chú này.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Quan hệ tới nhân viên đã tạo ghi chú chăm sóc.
     * =====================================================================
     *
     * INPUT: không. OUTPUT: BelongsTo. SIDE EFFECT: không.
     * =====================================================================
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
