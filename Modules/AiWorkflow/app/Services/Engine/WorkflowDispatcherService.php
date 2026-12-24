<?php

namespace Modules\AiWorkflow\Services\Engine;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối tìm phiên chạy đang chờ (`waiting_input` /
 * `waiting_approval`) để tiếp tục, hoặc khởi tạo phiên chạy mới kèm
 * khóa nguyên tử `Cache::lock` chống chạy đè khi khách nhắn dồn tin.
 * =====================================================================
 */
class WorkflowDispatcherService implements WorkflowDispatcherContract
{
    public function __construct(
        private readonly WorkflowGraphRunner $runner,
    ) {}

    public function dispatch(WorkflowDispatchInputDto $input): array
    {
        if ($input->correlationId !== null) {
            $lockKey = sprintf(
                'ai_wf_run:%s:%d:%s',
                $input->correlationType,
                $input->correlationId,
                $input->isSandbox ? 'sbx' : 'live',
            );

            return Cache::lock($lockKey, 30)->block(10, fn (): array => $this->dispatchUnlocked($input));
        }

        return $this->dispatchUnlocked($input);
    }

    public function hasActiveRun(string $correlationType, int $correlationId): bool
    {
        return AiWorkflowRun::query()
            ->forCorrelation($correlationType, $correlationId)
            ->active()
            ->where('is_sandbox', false)
            ->exists();
    }

    public function cancelActiveRuns(string $correlationType, int $correlationId, ?string $reason = null): int
    {
        return AiWorkflowRun::query()
            ->forCorrelation($correlationType, $correlationId)
            ->active()
            ->update([
                'status'           => WorkflowRunStatus::Cancelled->value,
                'timeout_at'       => null,
                'completed_at'     => now(),
                'last_activity_at' => now(),
                'last_error'       => $reason,
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatchUnlocked(WorkflowDispatchInputDto $input): array
    {
        $existingRun = null;
        if ($input->correlationId !== null) {
            $runQuery = AiWorkflowRun::query()
                ->forCorrelation($input->correlationType, $input->correlationId)
                ->whereIn('status', [
                    WorkflowRunStatus::WaitingInput->value,
                    WorkflowRunStatus::WaitingApproval->value,
                ])
                ->where('is_sandbox', $input->isSandbox)
                ->latest('id');

            if ($input->workflowId !== null) {
                $runQuery->where('workflow_id', $input->workflowId);
            }

            $existingRun = $runQuery->first();
        }

        if ($existingRun !== null) {
            return $this->runner->run($existingRun, $input);
        }

        $workflow = $this->resolveTargetWorkflow($input);
        $pinnedVersion = $input->isSandbox && (bool) ($input->payload['use_draft_graph'] ?? false)
            ? 0
            : (int) ($workflow->published_version ?? 0);

        if (! $input->isSandbox && $pinnedVersion <= 0) {
            throw new InvalidArgumentException("Quy trình `{$workflow->code}` chưa được xuất bản (Publish) nên không thể chạy live.");
        }

        $newRun = AiWorkflowRun::query()->create([
            'workflow_id'      => $workflow->id,
            'workflow_version' => $pinnedVersion,
            'correlation_type' => $input->correlationType,
            'correlation_id'   => $input->correlationId,
            'status'           => WorkflowRunStatus::Running->value,
            'current_node_id'  => null,
            'state_json'       => [],
            'is_sandbox'       => $input->isSandbox,
            'started_at'       => now(),
            'last_activity_at' => now(),
        ]);

        return $this->runner->run($newRun, $input);
    }

    private function resolveTargetWorkflow(WorkflowDispatchInputDto $input): AiWorkflow
    {
        if ($input->workflowId !== null) {
            $query = AiWorkflow::query()->whereKey($input->workflowId);
            if (! $input->isSandbox) {
                $query->published();
            }

            $found = $query->first();
            if ($found === null) {
                throw new InvalidArgumentException("Không tìm thấy quy trình Workflow #{$input->workflowId} sẵn sàng thực thi.");
            }

            return $found;
        }

        if ($input->workflowCode !== null && $input->workflowCode !== '') {
            $query = AiWorkflow::query()->where('code', $input->workflowCode);
            if (! $input->isSandbox) {
                $query->published();
            }

            $found = $query->first();
            if ($found === null) {
                throw new InvalidArgumentException("Không tìm thấy quy trình Workflow `{$input->workflowCode}` sẵn sàng thực thi.");
            }

            return $found;
        }

        $found = AiWorkflow::query()
            ->published()
            ->where('trigger_type', $input->triggerType)
            ->orderByDesc('id')
            ->first();

        if ($found === null) {
            throw new InvalidArgumentException("Không có quy trình Workflow nào đang kích hoạt cho trigger `{$input->triggerType}`.");
        }

        return $found;
    }
}
