<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_learning_eval_runs` — Lưu 1 phiên chạy kiểm
 * chứng A/B (Baseline không Scenario vs Candidate có Scenario).
 * =====================================================================
 */
class AiLearningEvalRun extends Model
{
    protected $table = 'ai_learning_eval_runs';

    protected $fillable = [
        'name',
        'ai_agent_id',
        'knowledge_domain',
        'mode',
        'status',
        'scenario_ids_json',
        'config_snapshot_json',
        'metrics_json',
        'recommendation',
        'initiated_by',
    ];

    protected function casts(): array
    {
        return [
            'ai_agent_id'          => 'integer',
            'scenario_ids_json'    => 'array',
            'config_snapshot_json' => 'array',
            'metrics_json'         => 'array',
            'initiated_by'         => 'integer',
        ];
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(AiAgent::class, 'ai_agent_id');
    }

    public function results(): HasMany
    {
        return $this->hasMany(AiLearningEvalResult::class, 'eval_run_id')->orderBy('id');
    }
}
