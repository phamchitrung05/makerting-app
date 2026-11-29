<?php

namespace Modules\AiAgentStudio\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\DTOs\AgentRunInputDto;
use Modules\AiAgentStudio\Models\AiAgentExecution;
use Modules\AiAgentStudio\Services\AgentStudioRunner;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job chạy AI Agent bất đồng bộ trên queue `ai-agent`.
 * =====================================================================
 *
 * Kết nối trực tiếp `AgentStudioRunner` với `TaskCenter` (`SystemTaskRun`):
 * tránh timeout HTTP 504 cho các Agent nhiều bước hoặc có gọi Tool nặng
 * (sinh ảnh, tổng hợp nội dung dài).
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct() : gán queue `ai-agent`, timeout 300s, tries=1, afterCommit().
 * - handle()      : start task → chạy `AgentStudioRunner::executePrepared()` → complete/fail.
 * - failed()      : chốt trạng thái thất bại nếu worker chết bất ngờ.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : executionId, taskRunId, inputPayload (từ AgentRunInputDto::toArray()).
 * - OUTPUT: void — cập nhật đồng bộ `ai_agent_executions` và `system_task_runs`.
 * =====================================================================
 */
class RunStudioAgentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Timeout 300 giây cho Agent chạy nhiều bước/tool. */
    public int $timeout = 300;

    /** Không tự retry vô điều kiện để tránh gọi lại Tool/tốn token trùng. */
    public int $tries = 1;

    /**
     * @param  array<string, mixed>  $inputPayload
     */
    public function __construct(
        public readonly string $executionId,
        public readonly string $taskRunId,
        public readonly array $inputPayload,
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('aiagentstudio.default_queue', 'ai-agent'));
    }

    /**
     * CHỨC NĂNG: Thực thi lượt chạy Agent và đồng bộ trạng thái về TaskCenter.
     * INPUT: TaskTrackerContract, AgentStudioRunner (DI). OUTPUT: void.
     */
    public function handle(
        TaskTrackerContract $tracker,
        AgentStudioRunner $runner,
    ): void {
        if (function_exists('set_time_limit')) {
            @set_time_limit(PHP_SAPI === 'cli' ? 0 : (int) $this->timeout);
        }

        $execution = AiAgentExecution::query()->find($this->executionId);
        if ($execution === null) {
            $tracker->fail($this->taskRunId, 'execution_not_found', 'Không tìm thấy bản ghi thực thi Agent.');

            return;
        }

        try {
            $tracker->start($this->taskRunId);
        } catch (Throwable) {
            // Không chặn thực thi nếu start() chỉ cập nhật trạng thái phụ.
        }

        try {
            $input = AgentRunInputDto::fromArray($this->inputPayload);
            $result = $runner->executePrepared($execution, $input);

            $tracker->complete($this->taskRunId, [
                'execution_id' => $result->executionId,
                'agent_id' => $result->agentId,
                'agent_code' => $result->agentCode,
                'ai_run_id' => $result->aiRunId,
                'conversation_id' => $result->conversationId,
                'tool_calls_count' => count($result->toolTraces),
                'usage' => $result->usage,
            ]);
        } catch (Throwable $e) {
            $code = $e instanceof AiGatewayException ? $e->errorCode() : 'agent_execution_failed';
            $message = Str::limit($e->getMessage() ?: get_class($e), 1000);

            $execution->refresh();
            if ($execution->status !== AiAgentExecution::STATUS_FAILED) {
                $execution->markFailed($code, $message);
            }

            $tracker->fail($this->taskRunId, $code, $message);
        }
    }

    /**
     * CHỨC NĂNG: Hook khi Job lỗi đột ngột ngoài `handle()` (ví dụ vượt timeout worker).
     * INPUT: Throwable $exception. OUTPUT: void.
     */
    public function failed(Throwable $exception): void
    {
        $code = $exception instanceof AiGatewayException ? $exception->errorCode() : 'job_failed';
        $message = Str::limit($exception->getMessage() ?: get_class($exception), 1000);

        $execution = AiAgentExecution::query()->find($this->executionId);
        if ($execution !== null && $execution->status !== AiAgentExecution::STATUS_FAILED) {
            $execution->markFailed($code, $message);
        }

        try {
            app(TaskTrackerContract::class)->fail($this->taskRunId, $code, $message);
        } catch (Throwable) {
            // Bỏ qua nếu task run không tồn tại.
        }
    }
}
