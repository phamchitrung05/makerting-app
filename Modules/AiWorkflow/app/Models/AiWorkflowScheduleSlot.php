<?php

namespace Modules\AiWorkflow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\AiWorkflow\Enums\WorkflowScheduleSlotStatus;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model bảng `ai_workflow_schedule_slots` (một lượt hẹn giờ
 * của một quy trình).
 * =====================================================================
 */
class AiWorkflowScheduleSlot extends Model
{
    protected $table = 'ai_workflow_schedule_slots';

    protected $fillable = [
        'workflow_id',
        'slot_at',
        'status',
        'run_id',
        'error',
        'notified_at',
    ];

    /** CHỨC NĂNG: Khai báo ép kiểu. OUTPUT: array<string, string>. */
    protected function casts(): array
    {
        return [
            'workflow_id' => 'integer',
            'slot_at'     => 'datetime',
            'status'      => WorkflowScheduleSlotStatus::class,
            'run_id'      => 'integer',
            'notified_at' => 'datetime',
        ];
    }

    /** CHỨC NĂNG: Quy trình sở hữu lượt này (kể cả đã xóa mềm). */
    public function workflow(): BelongsTo
    {
        return $this->belongsTo(AiWorkflow::class, 'workflow_id')->withTrashed();
    }
}
