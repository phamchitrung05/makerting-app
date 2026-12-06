<?php

namespace Modules\OmniInbox\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model hồ sơ khách hàng nhắn tin (`inbox_contacts`).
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
        'email',
        'address',
        'profile_meta_json',
        'notes',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'profile_meta_json' => 'array',
            'last_seen_at'      => 'datetime',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(InboxChannel::class, 'inbox_channel_id');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(InboxConversation::class, 'inbox_contact_id');
    }
}
