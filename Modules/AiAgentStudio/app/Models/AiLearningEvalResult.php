<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model `ai_learning_eval_results` — Kết quả chi tiết
 * từng ca trong phiên Replay A/B & phiếu chấm điểm mù của nhân viên.
 * =====================================================================
 */
class AiLearningEvalResult extends Model
{
    protected $table = 'ai_learning_eval_results';

    protected $fillable = [
        'eval_run_id',
        'eval_case_id',
        'matched_qa_ids_json',
        'matched_scenario_ids_json',
        'qa_hit_in_top10',
        'scenario_hit',
        'baseline_reply',
        'candidate_reply',
        'blind_order',
        'human_verdict',
        'human_scores_json',
        'human_note',
        'reviewed_by',
        'reviewed_at',
        'safety_flags_json',
        'latency_ms',
    ];

    protected function casts(): array
    {
        return [
            'eval_run_id'               => 'integer',
            'eval_case_id'              => 'integer',
            'matched_qa_ids_json'       => 'array',
            'matched_scenario_ids_json' => 'array',
            'qa_hit_in_top10'           => 'boolean',
            'scenario_hit'              => 'boolean',
            'human_scores_json'         => 'array',
            'reviewed_by'               => 'integer',
            'reviewed_at'               => 'datetime',
            'safety_flags_json'         => 'array',
            'latency_ms'                => 'integer',
        ];
    }

    public function evalRun(): BelongsTo
    {
        return $this->belongsTo(AiLearningEvalRun::class, 'eval_run_id');
    }

    public function evalCase(): BelongsTo
    {
        return $this->belongsTo(AiLearningEvalCase::class, 'eval_case_id');
    }
}
