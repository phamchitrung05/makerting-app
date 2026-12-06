<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Identity\Models\User;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model tin nhắn trong hội thoại (`inbox_messages`).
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

    protected function casts(): array
    {
        return [
            'attachments_json'      => 'array',
            'was_ai_edited'         => 'boolean',
            'platform_payload_json' => 'array',
            'sent_at'               => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InboxConversation::class, 'conversation_id');
    }

    public function senderUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }
}
