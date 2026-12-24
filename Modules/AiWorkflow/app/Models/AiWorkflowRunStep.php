<?php

namespace Modules\AiWorkflow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Eloquent Model cho bảng `ai_workflow_run_steps`
 * (nhật ký bất biến từng bước chạy node phục vụ Debug & Replay Canvas).
 * =====================================================================
 */
class AiWorkflowRunStep extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_workflow_run_steps';

    protected $fillable = [
        'run_id',
        'step_no',
        'node_id',
        'node_type',
        'execution_mode',
        'status',
        'input_json',
        'output_json',
        'edge_handle_taken',
        'ai_execution_id',
        'duration_ms',
        'error_message',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'run_id'      => 'integer',
            'step_no'     => 'integer',
            'input_json'  => 'array',
            'output_json' => 'array',
            'duration_ms' => 'integer',
            'created_at'  => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AiWorkflowRun::class, 'run_id');
    }
}
