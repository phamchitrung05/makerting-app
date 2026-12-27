<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_learning_eval_cases` — Bộ ca kiểm thử chuẩn
 * phục vụ đo Recall@10 Q&A và Replay A/B Tình huống (Pha 3).
 * =====================================================================
 */
class AiLearningEvalCase extends Model
{
    protected $table = 'ai_learning_eval_cases';

    protected $fillable = [
        'title',
        'case_type',
        'knowledge_domain',
        'input_context',
        'customer_message',
        'expected_behavior',
        'forbidden_patterns_json',
        'expected_knowledge_id',
        'expected_scenario_id',
        'source_episode_id',
        'is_active',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'forbidden_patterns_json' => 'array',
            'expected_knowledge_id'   => 'integer',
            'expected_scenario_id'    => 'integer',
            'source_episode_id'       => 'integer',
            'is_active'               => 'boolean',
            'created_by'              => 'integer',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function sourceEpisode(): BelongsTo
    {
        return $this->belongsTo(AiLearningEpisode::class, 'source_episode_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(AiLearningEvalResult::class, 'eval_case_id');
    }
}
