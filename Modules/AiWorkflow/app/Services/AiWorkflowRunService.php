<?php

namespace Modules\AiWorkflow\Services;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\Engine\WorkflowDispatcherService;
use Modules\AiWorkflow\Services\Engine\WorkflowGraphRunner;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Service điều phối truy vấn, Sandbox giả lập, Tua nhanh
 * Timeout và Duyệt / Hủy / Chuyển nhân viên cho `AiWorkflowRun`
 * (`AiWorkflowRunService` — dùng chung cho `AiWorkflowRunController` và
 * `ControlWorkflowRunTool`).
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), paginateForWorkflow(), summaryForWorkflow(): phụ thuộc và truy vấn giám sát.
 * - simulateTurn(), simulateTimeout(), approveRun(): giả lập và tiếp tục phiên theo đúng chế độ.
 * - cancelRun(), escalateRun(), runWithLock(): thay đổi trạng thái dưới khóa theo chế độ.
 * - loadUpdatedRunAndSteps(): trả phiên và các bước mới.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): Workflow/run và thao tác → kết quả hoặc lỗi trạng thái.
 * =====================================================================
 */
class AiWorkflowRunService
{
    /** INPUT: Dispatcher, runner và registry phản hồi. OUTPUT: Service điều phối run. */
    public function __construct(
        private readonly WorkflowDispatcherService $dispatcher,
        private readonly WorkflowGraphRunner $runner,
        private readonly WorkflowChannelResponderRegistry $responderRegistry,
    ) {}

    /**
     * INPUT: Workflow, bộ lọc và trang. OUTPUT: Danh sách phiên phân trang.
     * @param  array<string, mixed>  $filters
     */
    public function paginateForWorkflow(AiWorkflow $workflow, array $filters, int $perPage = 20, int $page = 1): LengthAwarePaginator
    {
        $query = AiWorkflowRun::query()
            ->where('workflow_id', $workflow->id)
            ->withCount('steps');

        if (($status = trim((string) ($filters['status'] ?? ''))) !== '') {
            $query->where('status', $status);
        }

        if (($corrType = trim((string) ($filters['correlation_type'] ?? ''))) !== '') {
            $query->where('correlation_type', $corrType);
        }

        if (isset($filters['is_sandbox']) && $filters['is_sandbox'] !== '') {
            $query->where('is_sandbox', filter_var($filters['is_sandbox'], FILTER_VALIDATE_BOOLEAN));
        }

        if (isset($filters['is_shadow']) && $filters['is_shadow'] !== '') {
            $query->where('is_shadow', filter_var($filters['is_shadow'], FILTER_VALIDATE_BOOLEAN));
        }

        $modeFilter = strtolower(trim((string) ($filters['run_mode'] ?? '')));
        if ($modeFilter === 'live') {
            $query->where('is_sandbox', false)->where('is_shadow', false);
        } elseif ($modeFilter === 'shadow') {
            $query->where('is_shadow', true);
        } elseif ($modeFilter === 'sandbox') {
            $query->where('is_sandbox', true);
        }

        return $query->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
    }

    /**
     * INPUT: ID Workflow. OUTPUT: Số lượng phiên theo chế độ và trạng thái.
     * @return array{all: int, live: int, shadow: int, sandbox: int, waiting: int, failed: int}
     */
    public function summaryForWorkflow(int $workflowId): array
    {
        $summaryRow = AiWorkflowRun::query()
            ->where('workflow_id', $workflowId)
            ->selectRaw('COUNT(*) as total_all')
            ->selectRaw('SUM(CASE WHEN is_sandbox = 0 AND is_shadow = 0 THEN 1 ELSE 0 END) as live_count')
            ->selectRaw('SUM(CASE WHEN is_shadow = 1 THEN 1 ELSE 0 END) as shadow_count')
            ->selectRaw('SUM(CASE WHEN is_sandbox = 1 THEN 1 ELSE 0 END) as sandbox_count')
            ->selectRaw(
                'SUM(CASE WHEN status IN (?, ?) THEN 1 ELSE 0 END) as waiting_count',
                [WorkflowRunStatus::WaitingInput->value, WorkflowRunStatus::WaitingApproval->value],
            )
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed_count', [WorkflowRunStatus::Failed->value])
            ->first();

        return [
            'all'     => (int) ($summaryRow?->total_all ?? 0),
            'live'    => (int) ($summaryRow?->live_count ?? 0),
            'shadow'  => (int) ($summaryRow?->shadow_count ?? 0),
            'sandbox' => (int) ($summaryRow?->sandbox_count ?? 0),
            'waiting' => (int) ($summaryRow?->waiting_count ?? 0),
            'failed'  => (int) ($summaryRow?->failed_count ?? 0),
        ];
    }

    /**
     * Chạy thử 1 lượt chat giả lập trên Sandbox (`is_sandbox = true`).
     * INPUT: Workflow, dữ liệu đã kiểm định và user. OUTPUT: Phiên/bước mới hoặc run null khi Entry Guard từ chối.
     * SIDE EFFECT: Dispatch phiên Sandbox, không tạo run nếu bị từ chối.
     *
     * @param  array<string, mixed>  $validated
     * @return array{run: ?AiWorkflowRun, result: array<string, mixed>, new_steps: Collection<int, AiWorkflowRunStep>}
     */
    public function simulateTurn(AiWorkflow $workflow, array $validated, ?int $userId = null): array
    {
        $message = isset($validated['message']) ? trim((string) $validated['message']) : null;
        $useDraft = array_key_exists('use_draft_graph', $validated) ? (bool) $validated['use_draft_graph'] : true;

        $existingRun = null;
        $lastStepNoBefore = 0;

        if (! empty($validated['run_id'])) {
            $existingRun = AiWorkflowRun::query()
                ->where('workflow_id', $workflow->id)
                ->where('is_sandbox', true)
                ->find((int) $validated['run_id']);

            if ($existingRun === null) {
                throw new InvalidArgumentException('not_found:Không tìm thấy phiên Sandbox hợp lệ cho quy trình này.');
            }

            if (! $existingRun->statusEnum()->isActive()) {
                throw new InvalidArgumentException('Phiên Sandbox này đã kết thúc. Vui lòng bấm Làm mới phiên để chạy kịch bản mới.');
            }

            $lastStepNoBefore = (int) AiWorkflowRunStep::query()
                ->where('run_id', $existingRun->id)
                ->max('step_no');
        }

        $correlationId = $existingRun?->correlation_id
            ? (int) $existingRun->correlation_id
            : random_int(100000000, 999999999);

        $triggerType = $existingRun
            ? 'inbox_message'
            : (trim((string) ($validated['trigger_type'] ?? '')) ?: (string) ($workflow->trigger_type ?: 'manual'));

        $payload = [
            'use_draft_graph'    => $useDraft,
            'bypass_entry_guard' => ! (bool) ($validated['respect_entry_guard'] ?? false),
            'contact'            => (! empty($validated['contact']) && is_array($validated['contact']))
                ? $validated['contact']
                : ['name' => 'Khách Sandbox', 'phone' => '0900000000'],
        ];

        if (! empty($validated['initial_slots']) && is_array($validated['initial_slots'])) {
            $payload['initial_slots'] = $validated['initial_slots'];
        }

        if (! empty($validated['simulate_agent_code'])) {
            $payload['channel_agent_code'] = trim((string) $validated['simulate_agent_code']);
        }

        if (! empty($validated['simulate_persona_name'])) {
            $payload['ai_persona_name'] = trim((string) $validated['simulate_persona_name']);
        }

        $input = new WorkflowDispatchInputDto(
            triggerType: $triggerType,
            correlationType: 'sandbox',
            correlationId: $correlationId,
            workflowId: (int) $workflow->id,
            userId: $userId,
            messageText: $message !== '' ? $message : null,
            payload: $payload,
            isSandbox: true,
        );

        $summary = $this->dispatcher->dispatch($input);
        if (($summary['status'] ?? null) === 'declined_entry_guard' || empty($summary['run_id'])) {
            return ['run' => null, 'result' => $summary, 'new_steps' => collect()];
        }

        return $this->loadUpdatedRunAndSteps((int) $summary['run_id'], $summary, $lastStepNoBefore);
    }

    /**
     * Tua nhanh đồng hồ Timeout trên phiên Sandbox.
     * INPUT: Phiên Sandbox và user. OUTPUT: Kết quả tiếp tục; SIDE EFFECT: ghi run/steps dưới khóa.
     *
     * @return array{run: AiWorkflowRun, result: array<string, mixed>, new_steps: Collection<int, AiWorkflowRunStep>}
     */
    public function simulateTimeout(AiWorkflowRun $run, ?int $userId = null): array
    {
        if (! $run->is_sandbox) {
            throw new InvalidArgumentException('Chỉ cho phép tua nhanh Timeout trên phiên chạy Sandbox.');
        }

        if (! in_array($run->status, [WorkflowRunStatus::WaitingInput->value, WorkflowRunStatus::WaitingApproval->value], true)) {
            throw new InvalidArgumentException('Phiên Sandbox hiện không ở trạng thái đang chờ phản hồi để tua Timeout.');
        }

        $lastStepNoBefore = (int) AiWorkflowRunStep::query()->where('run_id', $run->id)->max('step_no');

        $timeoutInput = new WorkflowDispatchInputDto(
            triggerType: 'timeout',
            correlationType: $run->correlation_type,
            correlationId: $run->correlation_id,
            workflowId: (int) $run->workflow_id,
            userId: $userId,
            payload: [
                'force_edge_handle'     => $run->timeout_handle ?: 'timeout',
                'timeout_origin_node'   => $run->current_node_id,
                'timeout_missing_slots' => is_array($run->missing_slots_json) ? $run->missing_slots_json : [],
                'reminder_count'        => (int) $run->reminder_count,
            ],
            isSandbox: true,
        );

        $summary = $this->runWithLock($run, fn (): array => $this->runner->run($run->fresh(), $timeoutInput));

        return $this->loadUpdatedRunAndSteps((int) $run->id, $summary, $lastStepNoBefore);
    }

    /**
     * Mở khóa cổng `waiting_approval` với quyết định `approved` hoặc `rejected`.
     * INPUT: Phiên, quyết định, ghi chú và user. OUTPUT: Kết quả tiếp tục giữ nguyên Shadow/Sandbox.
     * SIDE EFFECT: Chạy graph dưới khóa, chỉ phiên live được phản hồi qua kênh.
     *
     * @return array{run: AiWorkflowRun, result: array<string, mixed>, new_steps: Collection<int, AiWorkflowRunStep>}
     */
    public function approveRun(AiWorkflowRun $run, string $decision, ?string $note = null, ?int $userId = null): array
    {
        if ($run->status !== WorkflowRunStatus::WaitingApproval->value) {
            throw new InvalidArgumentException('Phiên chạy hiện không ở cổng chờ duyệt.');
        }

        $cleanDecision = strtolower(trim($decision));
        if (! in_array($cleanDecision, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Quyết định duyệt chỉ nhận `approved` hoặc `rejected`.');
        }

        $lastStepNoBefore = (int) AiWorkflowRunStep::query()->where('run_id', $run->id)->max('step_no');

        $input = new WorkflowDispatchInputDto(
            triggerType: 'approval',
            correlationType: $run->correlation_type,
            correlationId: $run->correlation_id,
            workflowId: (int) $run->workflow_id,
            userId: $userId,
            payload: [
                'approval_decision' => $cleanDecision,
                'approval_note'     => $note !== null && trim($note) !== '' ? trim($note) : null,
            ],
            isSandbox: (bool) $run->is_sandbox,
            isShadow: (bool) $run->is_shadow,
        );

        $summary = $this->runWithLock($run, fn (): array => $this->runner->run($run->fresh(), $input));

        return $this->loadUpdatedRunAndSteps((int) $run->id, $summary, $lastStepNoBefore);
    }

    /** INPUT: Phiên và lý do. OUTPUT: Phiên đã hủy; SIDE EFFECT: kiểm lại trạng thái và cập nhật dưới khóa. */
    public function cancelRun(AiWorkflowRun $run, ?string $reason = null): AiWorkflowRun
    {
        return $this->runWithLock($run, function () use ($run, $reason): AiWorkflowRun {
            $fresh = $run->fresh();
            if ($fresh === null || ! $fresh->statusEnum()->isActive()) {
                throw new InvalidArgumentException('Chỉ có thể hủy phiên chạy đang hoạt động.');
            }
            $finalReason = trim((string) $reason);
            $fresh->update([
                'status'           => WorkflowRunStatus::Cancelled->value,
                'timeout_at'       => null,
                'timeout_handle'   => null,
                'completed_at'     => now(),
                'last_activity_at' => now(),
                'last_error'       => $finalReason !== '' ? $finalReason : 'Đã hủy thủ công bởi quản trị viên.',
            ]);

            return $fresh->refresh()->load('steps');
        });
    }

    /** INPUT: Phiên, lý do và nguồn. OUTPUT: Phiên chuyển nhân viên; SIDE EFFECT: khóa cập nhật, chỉ live gọi responder. */
    public function escalateRun(AiWorkflowRun $run, ?string $reason = null, string $source = 'workflow_monitor'): AiWorkflowRun
    {
        return $this->runWithLock($run, function () use ($run, $reason, $source): AiWorkflowRun {
            $fresh = $run->fresh();
            if ($fresh === null || ! $fresh->statusEnum()->isActive()) {
                throw new InvalidArgumentException('Chỉ có thể chuyển nhân viên cho phiên chạy đang hoạt động.');
            }
            $finalReason = trim((string) $reason);
            $finalReason = $finalReason !== '' ? $finalReason : 'Chuyển nhân viên thủ công từ màn hình giám sát Workflow.';
            if (! $fresh->is_sandbox && ! $fresh->is_shadow && $fresh->correlation_id !== null) {
                $this->responderRegistry->get($fresh->correlation_type)?->escalate((int) $fresh->correlation_id, $finalReason, [
                    'workflow_id' => (int) $fresh->workflow_id,
                    'run_id'      => (int) $fresh->id,
                    'node_id'     => $fresh->current_node_id,
                    'source'      => $source,
                ]);
            }
            $state = is_array($fresh->state_json) ? $fresh->state_json : [];
            $state['escalate_reason'] = $finalReason;
            $fresh->update([
                'status'             => WorkflowRunStatus::Escalated->value,
                'state_json'         => $state,
                'missing_slots_json' => null,
                'timeout_at'         => null,
                'timeout_handle'     => null,
                'completed_at'       => now(),
                'last_activity_at'   => now(),
            ]);

            return $fresh->refresh()->load('steps');
        });
    }

    /**
     * INPUT: ID phiên, summary và số bước cũ. OUTPUT: Phiên mới nhất cùng các bước vừa thực thi.
     * @param  array<string, mixed>  $summary
     * @return array{run: AiWorkflowRun, result: array<string, mixed>, new_steps: Collection<int, AiWorkflowRunStep>}
     */
    private function loadUpdatedRunAndSteps(int $runId, array $summary, int $lastStepNoBefore): array
    {
        $updatedRun = AiWorkflowRun::query()->with('steps')->findOrFail($runId);
        $newSteps = $updatedRun->steps
            ->filter(static fn (AiWorkflowRunStep $step): bool => (int) $step->step_no > $lastStepNoBefore)
            ->values();

        return [
            'run'       => $updatedRun,
            'result'    => $summary,
            'new_steps' => $newSteps,
        ];
    }

    /**
     * INPUT: Phiên và callback. OUTPUT: Kết quả callback; SIDE EFFECT: giữ khóa 180 giây riêng cho live/Shadow/Sandbox.
     * @template TResult
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function runWithLock(AiWorkflowRun $run, callable $callback): mixed
    {
        if ($run->correlation_id !== null) {
            $lockKey = sprintf(
                'ai_wf_run:%s:%d:%s',
                $run->correlation_type,
                $run->correlation_id,
                $run->is_sandbox ? 'sbx' : ($run->is_shadow ? 'shd' : 'live'),
            );

            return Cache::lock($lockKey, 180)->block(10, $callback);
        }

        return $callback();
    }
}
