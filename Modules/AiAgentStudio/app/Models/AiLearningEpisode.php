<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\AiAgentStudio\Enums\EpisodeStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_learning_episodes` — Mảnh tình huống rút từ
 * lịch sử hội thoại, tách biệt `context_before` (trước quyết định) với
 * `observed_action` & `outcome` (sau quyết định).
 * =====================================================================
 */
class AiLearningEpisode extends Model
{
    protected $table = 'ai_learning_episodes';

    protected $fillable = [
        'knowledge_domain',
        'channel_scope_id',
        'source_module',
        'conversation_id',
        'case_key',
        'decision_message_id',
        'source_message_ids_json',
        'episode_hash',
        'context_before',
        'signals_json',
        'observed_action',
        'staff_response_excerpt',
        'outcome',
        'actor_type',
        'was_staff_corrected',
        'assigned_scenario_id',
        'status',
        'extractor_version',
    ];

    protected function casts(): array
    {
        return [
            'channel_scope_id'        => 'integer',
            'conversation_id'         => 'integer',
            'decision_message_id'     => 'integer',
            'source_message_ids_json' => 'array',
            'signals_json'            => 'array',
            'was_staff_corrected'     => 'boolean',
            'assigned_scenario_id'    => 'integer',
            'status'                  => EpisodeStatus::class,
        ];
    }

    public function scenario(): BelongsTo
    {
        return $this->belongsTo(AiScenario::class, 'assigned_scenario_id');
    }
}
