<?php

namespace Modules\AiAgentStudio\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\CoreAi\Models\AiRun;
use Modules\TaskCenter\Models\AiUsageLog;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Model AiAgentExecution — nhật ký 1 lượt chạy Agent.
 * =====================================================================
 *
 * Lưu vòng đời thực thi (`queued|running|completed|failed|cancelled`),
 * kết nối chéo giữa `AiAgent` với hội thoại `laravel/ai` (`conversation_id`),
 * lượt chạy `AiRun` của `CoreAi` (`ai_run_id`) và tác vụ nền `SystemTaskRun`
 * của `TaskCenter` (`task_run_id`).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - casts()         : ép kiểu JSON và datetime.
 * - agent()         : quan hệ AiAgent gốc.
 * - aiRun()         : quan hệ AiRun (CoreAi telemetry/chi phí).
 * - taskRun()       : quan hệ SystemTaskRun (TaskCenter job ngầm).
 * - markRunning()   : chuyển trạng thái sang `running`.
 * - markCompleted() : chốt kết quả, tool_trace_json và thời điểm hoàn tất.
 * - markFailed()    : ghi mã lỗi, thông điệp và thời điểm thất bại.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : Bản ghi `ai_agent_executions` (khóa chính UUID).
 * - OUTPUT: Eloquent Model + helper cập nhật vòng đời an toàn.
 * =====================================================================
 */
class AiAgentExecution extends Model
{
    use HasUuids;

    public const STATUS_QUEUED = 'queued';
    public const STATUS_RUNNING = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED = 'failed';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_QUEUED,
        self::STATUS_RUNNING,
        self::STATUS_COMPLETED,
        self::STATUS_FAILED,
        self::STATUS_CANCELLED,
    ];

    protected $table = 'ai_agent_executions';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'ai_agent_id',
        'conversation_id',
        'ai_run_id',
        'task_run_id',
        'initiated_by',
        'channel_group_id',
        'status',
        'input_summary',
        'compiled_prompt_json',
        'output_text',
        'output_data_json',
        'tool_trace_json',
        'error_code',
        'error_message',
        'started_at',
        'completed_at',
    ];

    /**
     * CHỨC NĂNG: Khai báo kiểu cast cho JSON và timestamp.
     * INPUT: không. OUTPUT: array<string, string>.
     */
    protected function casts(): array
    {
        return [
            'compiled_prompt_json' => 'array',
            'output_data_json' => 'array',
            'tool_trace_json' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    /**
     * CHỨC NĂNG: Quan hệ tới AiAgent đã thực thi.
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function agent(): BelongsTo
    {
        return $this->belongsTo(AiAgent::class, 'ai_agent_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới AiRun (CoreAi token/USD telemetry).
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function aiRun(): BelongsTo
    {
        return $this->belongsTo(AiRun::class, 'ai_run_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới SystemTaskRun (TaskCenter job nền).
     * INPUT: không. OUTPUT: BelongsTo.
     */
    public function taskRun(): BelongsTo
    {
        return $this->belongsTo(SystemTaskRun::class, 'task_run_id');
    }

    /**
     * CHỨC NĂNG: Quan hệ tới bản ghi chi phí/token `AiUsageLog` theo `ai_run_id`.
     * INPUT: không. OUTPUT: HasOne.
     */
    public function usageLog(): HasOne
    {
        return $this->hasOne(AiUsageLog::class, 'ai_run_id', 'ai_run_id');
    }

    /**
     * CHỨC NĂNG: Đánh dấu lượt thực thi đang chạy.
     * INPUT: không. OUTPUT: bool.
     * SIDE EFFECT: UPDATE status='running', started_at.
     */
    public function markRunning(): bool
    {
        return $this->forceFill([
            'status' => self::STATUS_RUNNING,
            'started_at' => $this->started_at ?? now(),
        ])->save();
    }

    /**
     * CHỨC NĂNG: Chốt lượt thực thi hoàn tất kèm kết quả và trace tool.
     * INPUT: ?outputText, ?outputData, ?toolTrace, ?aiRunId, ?conversationId.
     * OUTPUT: bool.
     * SIDE EFFECT: UPDATE status='completed', completed_at.
     */
    public function markCompleted(
        ?string $outputText = null,
        ?array $outputData = null,
        ?array $toolTrace = null,
        ?string $aiRunId = null,
        ?string $conversationId = null,
    ): bool {
        return $this->forceFill([
            'status' => self::STATUS_COMPLETED,
            'output_text' => $outputText,
            'output_data_json' => $outputData,
            'tool_trace_json' => $toolTrace,
            'ai_run_id' => $aiRunId ?? $this->ai_run_id,
            'conversation_id' => $conversationId ?? $this->conversation_id,
            'completed_at' => now(),
        ])->save();
    }

    /**
     * CHỨC NĂNG: Đánh dấu lượt thực thi thất bại kèm mã/chi tiết lỗi.
     * INPUT: errorCode, errorMessage, ?toolTrace, ?aiRunId.
     * OUTPUT: bool.
     * SIDE EFFECT: UPDATE status='failed', error_code, error_message, completed_at.
     */
    public function markFailed(
        string $errorCode,
        string $errorMessage,
        ?array $toolTrace = null,
        ?string $aiRunId = null,
    ): bool {
        return $this->forceFill([
            'status' => self::STATUS_FAILED,
            'error_code' => $errorCode,
            'error_message' => $errorMessage,
            'tool_trace_json' => $toolTrace ?? $this->tool_trace_json,
            'ai_run_id' => $aiRunId ?? $this->ai_run_id,
            'completed_at' => now(),
        ])->save();
    }
}
