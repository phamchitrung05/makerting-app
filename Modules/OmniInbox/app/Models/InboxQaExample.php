<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model kho mẫu Hỏi–Đáp tự học (`inbox_qa_examples`).
 * =====================================================================
 *
 * Lưu các cặp tình huống tư vấn đã ẩn danh PII (`customer_question`,
 * `staff_answer`, `ai_original_answer`, `tags_json`) phục vụ AI Agent tra cứu
 * qua `SearchApprovedQaTool` và duyệt trực tiếp trên giao diện OmniInbox.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): cast `tags_json`, `is_approved`, `usage_count`, `approved_at`.
 * - channel() / sourceConversation() / sourceMessage() / approver(): quan hệ Eloquent.
 * - scopeApproved(): chỉ lọc các mẫu đã được duyệt chính thức.
 * - scopeForChannel(): lọc mẫu dùng chung (`null`) hoặc riêng cho một kênh.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính Eloquent bảng `inbox_qa_examples`.
 * - OUTPUT: Bản ghi `InboxQaExample` kèm scope & quan hệ chuẩn.
 * =====================================================================
 */
class InboxQaExample extends Model
{
    protected $table = 'inbox_qa_examples';

    protected $fillable = [
        'inbox_channel_id',
        'source_conversation_id',
        'source_message_id',
        'source_type',
        'category',
        'customer_question',
        'ai_original_answer',
        'staff_answer',
        'tags_json',
        'is_approved',
        'usage_count',
        'approved_by',
        'approved_at',
    ];

    /**
     * CHỨC NĂNG: Khai báo cast cho cờ duyệt, mảng từ khóa và thời gian duyệt.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'tags_json'   => 'array',
            'is_approved' => 'boolean',
            'usage_count' => 'integer',
            'approved_at' => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Kênh OmniInbox gắn kèm (null = áp dụng chung cho toàn hệ thống).
     * INPUT: không. OUTPUT: BelongsTo<InboxChannel, $this>.
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(InboxChannel::class, 'inbox_channel_id');
    }

    /**
     * CHỨC NĂNG: Hội thoại nguồn nơi mẫu học được rút trích.
     * INPUT: không. OUTPUT: BelongsTo<InboxConversation, $this>.
     */
    public function sourceConversation(): BelongsTo
    {
        return $this->belongsTo(InboxConversation::class, 'source_conversation_id');
    }

    /**
     * CHỨC NĂNG: Tin nhắn nguồn (nếu học từ sửa nháp hoặc lưu thủ công 1 tin).
     * INPUT: không. OUTPUT: BelongsTo<InboxMessage, $this>.
     */
    public function sourceMessage(): BelongsTo
    {
        return $this->belongsTo(InboxMessage::class, 'source_message_id');
    }

    /**
     * CHỨC NĂNG: Nhân viên đã duyệt mẫu Q&A này.
     * INPUT: không. OUTPUT: BelongsTo<User, $this>.
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * CHỨC NĂNG: Scope chỉ lấy các mẫu đã được duyệt chính thức (`is_approved = true`).
     * INPUT: Builder $query. OUTPUT: Builder.
     */
    public function scopeApproved(Builder $query): Builder
    {
        return $query->where('is_approved', true);
    }

    /**
     * CHỨC NĂNG: Scope lọc mẫu dùng chung (`inbox_channel_id IS NULL`) hoặc thuộc đúng kênh.
     * INPUT: Builder $query, ?int $channelId. OUTPUT: Builder.
     */
    public function scopeForChannel(Builder $query, ?int $channelId): Builder
    {
        if ($channelId === null || $channelId <= 0) {
            return $query;
        }

        return $query->where(static function (Builder $sub) use ($channelId): void {
            $sub->whereNull('inbox_channel_id')
                ->orWhere('inbox_channel_id', $channelId);
        });
    }
}
