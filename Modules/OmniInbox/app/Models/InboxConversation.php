<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Identity\Models\User;
use Modules\Taxonomy\Traits\HasTaxonomy;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model cuộc hội thoại đa kênh (`inbox_conversations`).
 * =====================================================================
 */
class InboxConversation extends Model
{
    use HasTaxonomy;

    /** Scope taxonomy riêng cho nhãn phân loại hội thoại. */
    protected $taxonomyScope = 'omni_inbox';

    protected $table = 'inbox_conversations';

    protected $fillable = [
        'inbox_channel_id',
        'inbox_contact_id',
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
        'pending_ai_draft_text',
        'pending_ai_draft_meta_json',
        'context_json',
        'outcome',
    ];

    protected function casts(): array
    {
        return [
            'ai_paused_until'            => 'datetime',
            'unread_count'               => 'integer',
            'needs_human_attention'      => 'boolean',
            'last_message_at'            => 'datetime',
            'last_customer_message_at'   => 'datetime',
            'pending_ai_draft_meta_json' => 'array',
            'context_json'               => 'array',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(InboxChannel::class, 'inbox_channel_id');
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(InboxContact::class, 'inbox_contact_id');
    }

    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(InboxMessage::class, 'conversation_id')->orderBy('id');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $keyword = trim((string) $term);
        if ($keyword === '') {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($keyword): void {
            $sub->where('last_message_preview', 'like', "%{$keyword}%")
                ->orWhereHas('contact', function (Builder $contactQuery) use ($keyword): void {
                    $contactQuery->where('display_name', 'like', "%{$keyword}%")
                        ->orWhere('phone', 'like', "%{$keyword}%")
                        ->orWhere('external_user_id', 'like', "%{$keyword}%");
                });
        });
    }
}
