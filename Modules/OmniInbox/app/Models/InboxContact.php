<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Customer\Models\Customer;
use Modules\OmniInbox\Services\ContactPhoneNormalizerService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model hồ sơ khách hàng nhắn tin (`inbox_contacts`).
 * =====================================================================
 *
 * Lưu thông tin định danh khách hàng theo từng kênh (`external_user_id` như
 * Facebook PSID / Zalo User ID / Visitor Token) cùng thông tin CRM nội bộ.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): cast `profile_meta_json` sang array và `last_seen_at` sang datetime.
 * - channel(): quan hệ BelongsTo về `InboxChannel`.
 * - conversations(): quan hệ HasMany tới các cuộc hội thoại của khách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính Eloquent bảng `inbox_contacts`.
 * - OUTPUT: Bản ghi khách hàng và quan hệ tới kênh / hội thoại.
 * =====================================================================
 */
class InboxContact extends Model
{
    protected $table = 'inbox_contacts';

    protected $fillable = [
        'inbox_channel_id',
        'platform',
        'external_user_id',
        'display_name',
        'avatar_url',
        'phone',
        'phone_normalized',
        'email',
        'address',
        'profile_meta_json',
        'notes',
        'customer_id',
        'customer_linked_at',
        'customer_link_source',
        'last_seen_at',
    ];

    /**
     * CHỨC NĂNG: Tự động chuẩn hóa `phone` và `phone_normalized` về dạng `0909111222` trước khi lưu DB.
     * INPUT: không. OUTPUT: void.
     */
    protected static function booted(): void
    {
        static::saving(static function (self $contact): void {
            $normalized = ContactPhoneNormalizerService::normalize($contact->phone);
            $contact->phone_normalized = $normalized;

            if ($normalized !== null) {
                $contact->phone = $normalized;
            }
        });
    }

    /**
     * CHỨC NĂNG: Khai báo kiểu cast cho metadata nền tảng và thời điểm tương tác cuối.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'profile_meta_json'  => 'array',
            'customer_id'        => 'integer',
            'customer_linked_at' => 'datetime',
            'last_seen_at'       => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới kênh chat gốc mà khách hàng nhắn tới.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(InboxChannel::class, 'inbox_channel_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới hồ sơ khách hàng CRM (`customers`) đã liên kết.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'customer_id');
    }

    /**
     * CHỨC NĂNG: Danh sách các cuộc hội thoại gắn với khách hàng này.
     * INPUT: không. OUTPUT: HasMany.
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(InboxConversation::class, 'inbox_contact_id');
    }
}
