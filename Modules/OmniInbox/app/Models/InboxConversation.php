<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\OmniInbox\Services\ContactPhoneNormalizerService;
use Modules\Identity\Models\User;
use Modules\Media\Traits\HasMediaSlots;
use Modules\Taxonomy\Traits\HasTaxonomy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model cuộc hội thoại đa kênh (`inbox_conversations`).
 * =====================================================================
 *
 * Đại diện 1 luồng trò chuyện duy nhất giữa một `InboxChannel` và một
 * `InboxContact`, tích hợp `HasTaxonomy` (`scope = 'omni_inbox'`), lưu trạng thái
 * AI Mode, bản nháp AI chờ duyệt và mốc thời gian tính cửa sổ 24h/48h.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts(): cast datetime, boolean, integer và các cột JSON.
 * - channel() / contact() / assignedUser() / messages(): các quan hệ Eloquent.
 * - scopeSearch(Builder $query, ?string $term): tìm kiếm theo preview, tên/SĐT/PSID khách.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Thuộc tính Eloquent bảng `inbox_conversations`.
 * - OUTPUT: Bản ghi hội thoại kèm quan hệ và scope tìm kiếm Live Chat.
 * =====================================================================
 */
class InboxConversation extends Model
{
    use HasMediaSlots, HasTaxonomy;

    /** Scope taxonomy riêng cho nhãn phân loại hội thoại. */
    protected $taxonomyScope = 'omni_inbox';

    /** Map alias slot media đa hình gắn với hội thoại. */
    protected array $mediaSlots = [
        'ai_design' => 'inbox_conversation.ai_design',
        'sent'      => 'inbox_conversation.sent',
        'customer'  => 'inbox_conversation.customer',
    ];

    protected $table = 'inbox_conversations';

    protected $fillable = [
        'inbox_channel_id',
        'inbox_contact_id',
        'thread_type',
        'is_training',
        'is_executive_room',
        'status',
        'ai_mode',
        'ai_paused_until',
        'writing_profile_id',
        'visual_style_id',
        'assigned_user_id',
        'unread_count',
        'needs_human_attention',
        'escalation_reason',
        'debounce_token',
        'last_message_preview',
        'last_message_at',
        'last_customer_message_at',
        'staff_last_seen_message_id',
        'last_learned_message_id',
        'staff_last_seen_at',
        'ai_insights_json',
        'rolling_summary_json',
        'work_checklist_json',
        'internal_notes_json',
        'pending_ai_draft_text',
        'pending_ai_draft_meta_json',
        'context_json',
        'outcome',
    ];

    /**
     * CHỨC NĂNG: Khai báo kiểu cast cho cờ boolean, bộ đếm, JSON và các mốc thời gian.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'ai_paused_until'            => 'datetime',
            'is_training'                => 'boolean',
            'is_executive_room'          => 'boolean',
            'unread_count'               => 'integer',
            'needs_human_attention'      => 'boolean',
            'last_message_at'            => 'datetime',
            'last_customer_message_at'   => 'datetime',
            'staff_last_seen_message_id' => 'integer',
            'staff_last_seen_at'         => 'datetime',
            'ai_insights_json'           => 'array',
            'rolling_summary_json'       => 'array',
            'work_checklist_json'        => 'array',
            'internal_notes_json'        => 'array',
            'pending_ai_draft_meta_json' => 'array',
            'context_json'               => 'array',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới kênh kết nối sở hữu hội thoại.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(InboxChannel::class, 'inbox_channel_id');
    }

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại có phải Phòng Train AI chuyên biệt hay không.
     * INPUT: không. OUTPUT: bool.
     */
    public function isTrainingRoom(): bool
    {
        return (bool) ($this->is_training ?? false);
    }

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại có phải luồng Điều hành Trung tâm (Center Agent) không
     * (gồm Cách A bật trên từng Group hoặc Cách B thuộc kênh điều hành riêng `is_executive_channel`).
     * INPUT: không. OUTPUT: bool.
     */
    public function isExecutiveRoom(): bool
    {
        return (bool) ($this->is_executive_room ?? false)
            || (bool) ($this->channel?->setting('is_executive_channel') ?? false);
    }

    /**
     * CHỨC NĂNG: Kiểm tra hội thoại thuộc khu vực nội bộ (Phòng Train hoặc Phòng Điều hành),
     * không phải luồng chat khách hàng.
     * INPUT: không. OUTPUT: bool.
     */
    public function isInternalAssistantRoom(): bool
    {
        return $this->isTrainingRoom() || $this->isExecutiveRoom();
    }

    /**
     * CHỨC NĂNG: Scope loại bỏ Phòng Train và Phòng Điều hành khỏi thống kê khách hàng.
     * INPUT: \Illuminate\Database\Eloquent\Builder $query. OUTPUT: \Illuminate\Database\Eloquent\Builder.
     */
    public function scopeNonTraining(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->where('is_training', false)
            ->where('is_executive_room', false);
    }

    /**
     * CHỨC NĂNG: Quan hệ tới hồ sơ khách hàng (`InboxContact`) của hội thoại.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(InboxContact::class, 'inbox_contact_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới nhân viên (`User`) được phân công phụ trách hội thoại.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /**
     * CHỨC NĂNG: Danh sách tin nhắn (`InboxMessage`) sắp xếp tăng dần theo `id`.
     * INPUT: không. OUTPUT: HasMany.
     */
    public function messages(): HasMany
    {
        return $this->hasMany(InboxMessage::class, 'conversation_id')->orderBy('id');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Scope tìm kiếm hội thoại theo nội dung preview hoặc thông tin khách.
     * =====================================================================
     *
     * INPUT:
     * - $query: Eloquent Builder.
     * - $term: ?string từ khóa tìm kiếm (bỏ qua nếu rỗng).
     *
     * OUTPUT:
     * - Builder đã áp dụng điều kiện LIKE trên `last_message_preview` và `contact`
     *   (`display_name`, `phone`, `external_user_id`).
     * =====================================================================
     */
    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        $normalizedPhone = ContactPhoneNormalizerService::normalizeSearchFragment($keyword);

        return $query->where(function (Builder $sub) use ($keyword, $normalizedPhone): void {
            $sub->where('last_message_preview', 'like', "%{$keyword}%")
                ->orWhereHas('contact', function (Builder $contactQuery) use ($keyword, $normalizedPhone): void {
                    $contactQuery->where('display_name', 'like', "%{$keyword}%")
                        ->orWhere('phone', 'like', "%{$keyword}%")
                        ->orWhere('external_user_id', 'like', "%{$keyword}%");

                    if ($normalizedPhone !== null) {
                        $contactQuery->orWhere('phone_normalized', 'like', "%{$normalizedPhone}%");
                    }
                });
        });
    }
}
