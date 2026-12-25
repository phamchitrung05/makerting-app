<?php

namespace Modules\AiWorkflow\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `ai_workflow_runs`
 * (hồ sơ tiến độ từng phiên chạy, lưu `current_node_id` & `state_json`).
 * =====================================================================
 */
class AiWorkflowRun extends Model
{
    protected $table = 'ai_workflow_runs';

    protected $fillable = [
        'workflow_id',
        'workflow_version',
        'correlation_type',
        'correlation_id',
        'status',
        'current_node_id',
        'state_json',
        'missing_slots_json',
        'reminder_count',
        'timeout_at',
        'timeout_handle',
        'is_sandbox',
        'is_shadow',
        'started_at',
        'last_activity_at',
        'completed_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'workflow_id'        => 'integer',
            'workflow_version'   => 'integer',
            'correlation_id'     => 'integer',
            'state_json'         => 'array',
            'missing_slots_json' => 'array',
            'reminder_count'     => 'integer',
            'is_sandbox'         => 'boolean',
            'is_shadow'          => 'boolean',
            'timeout_at'         => 'datetime',
            'started_at'         => 'datetime',
            'last_activity_at'   => 'datetime',
            'completed_at'       => 'datetime',
        ];
    }

    public function statusEnum(): WorkflowRunStatus
    {
        return WorkflowRunStatus::tryFrom((string) $this->status) ?? WorkflowRunStatus::Running;
    }

    public function workflow(): BelongsTo
    {
        return $this->belongsTo(AiWorkflow::class, 'workflow_id');
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AiWorkflowRunStep::class, 'run_id')->orderBy('step_no');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereIn('status', WorkflowRunStatus::activeValues());
    }

    public function scopeForCorrelation(Builder $query, string $type, int $id): Builder
    {
        return $query->where('correlation_type', $type)
            ->where('correlation_id', $id);
    }

    public function scopeDueTimeout(Builder $query): Builder
    {
        return $query->whereIn('status', [
            WorkflowRunStatus::WaitingInput->value,
            WorkflowRunStatus::WaitingApproval->value,
        ])
            ->whereNotNull('timeout_at')
            ->where('timeout_at', '<=', now());
    }
}
