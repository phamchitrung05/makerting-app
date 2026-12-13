<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model tin nhắn trong hội thoại (`inbox_messages`).
 * =====================================================================
 *
 * Lưu chi tiết từng tin nhắn 2 chiều (`inbound`/`outbound`), người gửi
 * (`customer`/`staff`/`ai_auto`/`system`), tệp đính kèm, trạng thái gửi
 * và dấu vết chỉnh sửa bản nháp AI (`ai_suggested_content`, `was_ai_edited`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): cast JSON attachments/payload, boolean `was_ai_edited` và `sent_at`.
 * - conversation(): quan hệ BelongsTo về `InboxConversation`.
 * - senderUser(): quan hệ BelongsTo tới nhân viên gửi tin (`User`).
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính Eloquent bảng `inbox_messages`.
 * - OUTPUT: Bản ghi tin nhắn và quan hệ tới hội thoại / nhân viên.
 * =====================================================================
 */
class InboxMessage extends Model
{
    protected $table = 'inbox_messages';

    protected $fillable = [
        'conversation_id',
        'direction',
        'sender_type',
        'sender_user_id',
        'external_message_id',
        'reply_to_message_id',
        'message_type',
        'content',
        'attachments_json',
        'ai_suggested_content',
        'was_ai_edited',
        'ai_execution_id',
        'delivery_status',
        'error_code',
        'error_message',
        'platform_payload_json',
        'sent_at',
    ];

    /**
     * CHỨC NĂNG: Khai báo kiểu cast cho tệp đính kèm, payload gốc, `was_ai_edited` và `sent_at`.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'attachments_json'      => 'array',
            'was_ai_edited'         => 'boolean',
            'platform_payload_json' => 'array',
            'sent_at'               => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới cuộc hội thoại chứa tin nhắn này.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InboxConversation::class, 'conversation_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới nhân viên (`User`) đã gửi tin nhắn thủ công.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tự tham chiếu tới tin nhắn gốc được trích dẫn (Reply Quote).
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function replyToMessage(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_message_id');
    }
}
