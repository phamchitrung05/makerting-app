<?php

namespace Modules\AiWorkflow\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\Engine\WorkflowGraphRunner;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Queue Job kích hoạt nhánh `timeout` khi khách hàng
 * im lặng quá thời gian chờ trên một phiên `AiWorkflowRun`.
 * =====================================================================
 *
 * Bảo vệ 3 lớp:
 * 1. Khóa nguyên tử `Cache::lock` chung key với `WorkflowDispatcherService`
 *    để không chạy đè nếu khách vừa nhắn lại đúng giây đó.
 * 2. Kiểm tra lại `status` và `timeout_at <= now()` sau khi giữ lock.
 * 3. Tôn trọng `isPausedForHuman()`: nếu nhân viên đang chat tay hoặc hội thoại
 *    đã gắn cờ cần người hỗ trợ -> hủy `timeout_at` để AI không nhắc chồng lên.
 * CÁC HÀM/METHOD TRONG FILE: __construct(), uniqueId(), handle(), processLocked().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): ID phiên → kết quả timeout; bỏ qua Shadow và chống job trùng.
 * =====================================================================
 */
class TriggerWorkflowTimeoutJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 120;

    /** INPUT: ID phiên. OUTPUT: Job trên queue Workflow, duy nhất trong 120 giây. */
    public function __construct(
        public readonly int $runId,
    ) {
        $this->onQueue((string) config('aiworkflow.queue', 'ai-agent'));
    }

    /** INPUT: Không có. OUTPUT: Khóa duy nhất theo ID phiên cho queue. */
    public function uniqueId(): string
    {
        return 'ai_wf_timeout:' . $this->runId;
    }

    /** INPUT: Runner và registry phản hồi. OUTPUT: Kết quả timeout; SIDE EFFECT: khóa cùng dispatcher trong 180 giây. */
    public function handle(
        WorkflowGraphRunner $runner,
        WorkflowChannelResponderRegistry $responderRegistry,
    ): ?array {
        $probe = AiWorkflowRun::query()->find($this->runId);
        if ($probe === null) {
            return null;
        }

        if ($probe->correlation_id !== null) {
            $lockKey = sprintf(
                'ai_wf_run:%s:%d:%s',
                $probe->correlation_type,
                $probe->correlation_id,
                $probe->is_sandbox ? 'sbx' : ($probe->is_shadow ? 'shd' : 'live'),
            );

            return Cache::lock($lockKey, 180)->block(
                10,
                fn (): ?array => $this->processLocked($runner, $responderRegistry),
            );
        }

        return $this->processLocked($runner, $responderRegistry);
    }

    /**
     * INPUT: Runner/registry dưới khóa. OUTPUT: Kết quả hoặc null; SIDE EFFECT: chỉ live kiểm người thật, Shadow luôn bỏ qua.
     * @return array<string, mixed>|null
     */
    private function processLocked(
        WorkflowGraphRunner $runner,
        WorkflowChannelResponderRegistry $responderRegistry,
    ): ?array {
        $run = AiWorkflowRun::query()->find($this->runId);
        if ($run === null) {
            return null;
        }
        if ($run->is_shadow) {
            return null;
        }

        $waitingStatuses = [
            WorkflowRunStatus::WaitingInput->value,
            WorkflowRunStatus::WaitingApproval->value,
        ];

        if (! in_array($run->status, $waitingStatuses, true) || $run->timeout_at === null || $run->timeout_at->isFuture()) {
            return null;
        }

        if (! $run->is_sandbox && ! $run->is_shadow && $run->correlation_id !== null) {
            $responder = $responderRegistry->get($run->correlation_type);
            if ($responder !== null && $responder->isPausedForHuman((int) $run->correlation_id)) {
                $run->update([
                    'timeout_at'       => null,
                    'timeout_handle'   => null,
                    'last_activity_at' => now(),
                ]);

                return [
                    'run_id'  => (int) $run->id,
                    'skipped' => 'paused_for_human',
                ];
            }
        }

        $input = new WorkflowDispatchInputDto(
            triggerType: 'timeout',
            correlationType: $run->correlation_type,
            correlationId: $run->correlation_id,
            workflowId: (int) $run->workflow_id,
            payload: [
                'force_edge_handle'     => $run->timeout_handle ?: 'timeout',
                'timeout_origin_node'   => $run->current_node_id,
                'timeout_missing_slots' => is_array($run->missing_slots_json) ? $run->missing_slots_json : [],
                'reminder_count'        => (int) $run->reminder_count,
            ],
            isSandbox: (bool) $run->is_sandbox,
            isShadow: (bool) $run->is_shadow,
        );

        return $runner->run($run, $input);
    }
}
