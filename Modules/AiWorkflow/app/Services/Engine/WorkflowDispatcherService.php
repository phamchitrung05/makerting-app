<?php

namespace Modules\AiWorkflow\Services\Engine;

use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Contracts\WorkflowDispatcherContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Điều phối tìm phiên chạy đang chờ (`waiting_input` /
 * `waiting_approval`) để tiếp tục, hoặc khởi tạo phiên chạy mới kèm
 * khóa nguyên tử `Cache::lock` chống chạy đè khi khách nhắn dồn tin.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), dispatch(), dispatchByTrigger(), dispatchUnlocked(): khởi tạo/tiếp tục phiên.
 * - hasActiveRun(), cancelActiveRuns(), pauseTimeoutForCorrelation(): kiểm và điều khiển phiên live.
 * - findActiveRunSummary(), resolveRunNodeMetadata(): tóm tắt phiên và node hiện hành.
 * - listSelectableWorkflows(), isSelectableWorkflow(), resolveTargetWorkflow(): chọn Workflow.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): sự kiện/ngữ cảnh → summary hoặc lỗi; ghi run dưới khóa theo chế độ.
 * =====================================================================
 */
class WorkflowDispatcherService implements WorkflowDispatcherContract
{
    private readonly WorkflowRunStateManager $stateManager;

    /** INPUT: Runner, version service, state manager và Entry Guard. OUTPUT: Dispatcher sẵn sàng. */
    public function __construct(
        private readonly WorkflowGraphRunner $runner,
        private readonly AiWorkflowVersionService $versionService,
        ?WorkflowRunStateManager $stateManager = null,
        private readonly ?WorkflowEntryGuardEvaluator $entryGuard = null,
    ) {
        $this->stateManager = $stateManager ?? new WorkflowRunStateManager();
    }

    /** INPUT: Sự kiện Workflow. OUTPUT: Summary; SIDE EFFECT: chạy dưới khóa 180 giây riêng từng chế độ. */
    public function dispatch(WorkflowDispatchInputDto $input): array
    {
        if ($input->correlationId !== null) {
            $lockKey = sprintf(
                'ai_wf_run:%s:%d:%s',
                $input->correlationType,
                $input->correlationId,
                $input->isSandbox ? 'sbx' : ($input->isShadow ? 'shd' : 'live'),
            );

            return Cache::lock($lockKey, 180)->block(10, fn (): array => $this->dispatchUnlocked($input));
        }

        return $this->dispatchUnlocked($input);
    }

    /** INPUT: Trigger, correlation và payload. OUTPUT: Summary các Workflow; chỉ phiên live đang mở mới chặn dispatch. */
    public function dispatchByTrigger(
        string $triggerType,
        string $correlationType,
        ?int $correlationId = null,
        array $payload = [],
        ?string $messageText = null,
        ?int $userId = null,
        bool $skipIfActiveRun = true,
    ): array {
        $cleanTrigger = trim($triggerType);
        if ($cleanTrigger === '') {
            return [];
        }

        $workflows = AiWorkflow::query()
            ->published()
            ->where('trigger_type', $cleanTrigger)
            ->orderBy('id')
            ->get(['id', 'code', 'trigger_config_json']);

        $results = [];
        foreach ($workflows as $workflow) {
            if ($skipIfActiveRun && $correlationId !== null) {
                $alreadyOpen = AiWorkflowRun::query()
                    ->where('workflow_id', $workflow->id)
                    ->forCorrelation($correlationType, $correlationId)
                    ->active()
                    ->where('is_sandbox', false)
                    ->where('is_shadow', false)
                    ->exists();

                if ($alreadyOpen) {
                    continue;
                }
            }

            $results[] = $this->dispatch(new WorkflowDispatchInputDto(
                triggerType: $cleanTrigger,
                correlationType: $correlationType,
                correlationId: $correlationId,
                workflowId: (int) $workflow->id,
                userId: $userId,
                messageText: $messageText,
                payload: $payload,
                isSandbox: false,
            ));
        }

        return $results;
    }

    /** INPUT: Correlation. OUTPUT: Có phiên live đang hoạt động hay không. */
    public function hasActiveRun(string $correlationType, int $correlationId): bool
    {
        return AiWorkflowRun::query()
            ->forCorrelation($correlationType, $correlationId)
            ->active()
            ->where('is_sandbox', false)
            ->where('is_shadow', false)
            ->exists();
    }

    /** INPUT: Correlation và lý do. OUTPUT: Số phiên live bị hủy; SIDE EFFECT: không cập nhật Shadow/Sandbox. */
    public function cancelActiveRuns(string $correlationType, int $correlationId, ?string $reason = null): int
    {
        return AiWorkflowRun::query()
            ->forCorrelation($correlationType, $correlationId)
            ->active()
            ->where('is_sandbox', false)
            ->where('is_shadow', false)
            ->update([
                'status'           => WorkflowRunStatus::Cancelled->value,
                'timeout_at'       => null,
                'timeout_handle'   => null,
                'completed_at'     => now(),
                'last_activity_at' => now(),
                'last_error'       => $reason,
            ]);
    }

    /** INPUT: Correlation. OUTPUT: Số phiên live đã dừng lịch nhắc; SIDE EFFECT: xóa timeout. */
    public function pauseTimeoutForCorrelation(string $correlationType, int $correlationId): int
    {
        return AiWorkflowRun::query()
            ->forCorrelation($correlationType, $correlationId)
            ->active()
            ->where('is_sandbox', false)
            ->where('is_shadow', false)
            ->whereNotNull('timeout_at')
            ->update([
                'timeout_at'       => null,
                'timeout_handle'   => null,
                'last_activity_at' => now(),
            ]);
    }

    /** INPUT: Correlation. OUTPUT: Tóm tắt phiên live hoặc null; chỉ đọc DB. */
    public function findActiveRunSummary(string $correlationType, int $correlationId): ?array
    {
        $run = AiWorkflowRun::query()
            ->with('workflow:id,code,name,graph_json')
            ->forCorrelation($correlationType, $correlationId)
            ->where('is_sandbox', false)
            ->where('is_shadow', false)
            ->whereIn('status', [
                WorkflowRunStatus::Running->value,
                WorkflowRunStatus::WaitingInput->value,
                WorkflowRunStatus::WaitingApproval->value,
            ])
            ->latest('id')
            ->first();

        if ($run === null) {
            return null;
        }

        $nodeMeta = $this->resolveRunNodeMetadata($run);
        $missingKeys = is_array($run->missing_slots_json) ? array_values($run->missing_slots_json) : [];
        $slotLabelMap = $nodeMeta['slot_labels'];
        $missingSlots = array_map(static fn (string $key): array => [
            'key'   => $key,
            'label' => $slotLabelMap[$key] ?? $key,
        ], array_filter(array_map('strval', $missingKeys)));

        $state = $this->stateManager->normalize(is_array($run->state_json) ? $run->state_json : []);
        $collectedSlots = is_array($state['slots'] ?? null) ? $state['slots'] : [];
        $statusEnum = $run->statusEnum();

        return [
            'run_id'             => (int) $run->id,
            'workflow_id'        => (int) $run->workflow_id,
            'workflow_code'      => (string) ($run->workflow?->code ?? ''),
            'workflow_name'      => (string) ($run->workflow?->name ?? ('Workflow #' . $run->workflow_id)),
            'workflow_version'   => (int) $run->workflow_version,
            'status'             => $statusEnum->value,
            'status_label'       => $statusEnum->label(),
            'current_node_id'    => $run->current_node_id,
            'current_node_label' => $nodeMeta['label'],
            'current_node_type'  => $nodeMeta['type'],
            'missing_slots'      => array_values($missingSlots),
            'collected_slots'    => $collectedSlots,
            'brief_version'      => $this->stateManager->briefVersion($state),
            'followup_opted_out' => $this->stateManager->isFollowupOptedOut($state),
            'reminder_count'     => (int) $run->reminder_count,
            'timeout_at'         => $run->timeout_at?->toIso8601String(),
            'last_activity_at'   => $run->last_activity_at?->toIso8601String(),
        ];
    }

    /** INPUT: Module/trigger tùy chọn. OUTPUT: Các Workflow đã xuất bản để chọn. */
    public function listSelectableWorkflows(?string $moduleScope = null, ?string $triggerType = null): array
    {
        $query = AiWorkflow::query()
            ->published()
            ->orderByDesc('is_system')
            ->orderBy('name');

        if ($moduleScope !== null && trim($moduleScope) !== '') {
            $scope = trim($moduleScope);
            $query->whereIn('module_scope', array_values(array_unique([$scope, 'general'])));
        }

        if ($triggerType !== null && trim($triggerType) !== '') {
            $query->where('trigger_type', trim($triggerType));
        }

        return $query
            ->get(['id', 'code', 'name', 'module_scope', 'trigger_type', 'published_version', 'description'])
            ->map(static fn (AiWorkflow $wf): array => [
                'id'                => (int) $wf->id,
                'code'              => (string) $wf->code,
                'name'              => (string) $wf->name,
                'module_scope'      => (string) $wf->module_scope,
                'trigger_type'      => (string) $wf->trigger_type,
                'published_version' => (int) ($wf->published_version ?? 0),
                'description'       => $wf->description,
            ])
            ->values()
            ->all();
    }

    /** INPUT: ID Workflow và module tùy chọn. OUTPUT: Có thể chọn Workflow hay không. */
    public function isSelectableWorkflow(int $workflowId, ?string $moduleScope = null): bool
    {
        if ($workflowId <= 0) {
            return false;
        }

        $query = AiWorkflow::query()
            ->published()
            ->whereKey($workflowId);

        if ($moduleScope !== null && trim($moduleScope) !== '') {
            $scope = trim($moduleScope);
            $query->whereIn('module_scope', array_values(array_unique([$scope, 'general'])));
        }

        return $query->exists();
    }

    /**
     * Trích xuất tên hiển thị, loại node và từ điển nhãn slot từ snapshot phiên bản mà run đang ghim.
     * INPUT: Phiên chạy. OUTPUT: Nhãn node, loại và nhãn slot.
     *
     * @return array{label: ?string, type: ?string, slot_labels: array<string, string>}
     */
    private function resolveRunNodeMetadata(AiWorkflowRun $run): array
    {
        $graph = null;
        if ($run->workflow_version > 0) {
            $version = $this->versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($version !== null && is_array($version->graph_json)) {
                $graph = $version->graph_json;
            }
        }
        if ($graph === null && is_array($run->workflow?->graph_json)) {
            $graph = $run->workflow->graph_json;
        }

        $nodes = is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [];
        foreach ($nodes as $node) {
            if (! is_array($node) || (string) ($node['id'] ?? '') !== (string) $run->current_node_id) {
                continue;
            }

            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $slotLabels = [];
            foreach (is_array($data['slots'] ?? null) ? $data['slots'] : [] as $slot) {
                if (! is_array($slot)) {
                    continue;
                }
                $key = trim((string) ($slot['key'] ?? ''));
                if ($key !== '') {
                    $slotLabels[$key] = trim((string) ($slot['label'] ?? $key)) ?: $key;
                }
            }

            $label = trim((string) ($data['label'] ?? ($node['label'] ?? '')));

            return [
                'label'       => $label !== '' ? $label : ($run->current_node_id ?: null),
                'type'        => isset($node['type']) ? (string) $node['type'] : null,
                'slot_labels' => $slotLabels,
            ];
        }

        return [
            'label'       => $run->current_node_id ?: null,
            'type'        => null,
            'slot_labels' => [],
        ];
    }

    /**
     * INPUT: Sự kiện dưới khóa. OUTPUT: Summary hoặc từ chối Entry Guard; SIDE EFFECT: tạo/tiếp tục run.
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
                ->where('is_shadow', $input->isShadow)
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

        // Task 2: Cổng lọc tín hiệu (`Entry Guard`) — chỉ áp dụng khi chưa có phiên active để tránh ép khách vào luồng từ câu chào.
        $guardEvaluator = $this->entryGuard ?? (app()->bound(WorkflowEntryGuardEvaluator::class) ? app(WorkflowEntryGuardEvaluator::class) : null);
        if ($guardEvaluator !== null) {
            $guardDecision = $guardEvaluator->evaluate($workflow, $pinnedVersion, $input);
            if (! $guardDecision['allow']) {
                return [
                    'run_id'           => null,
                    'workflow_id'      => (int) $workflow->id,
                    'workflow_version' => $pinnedVersion,
                    'status'           => 'declined_entry_guard',
                    'entry_guard'      => $guardDecision,
                    'current_node_id'  => null,
                    'state'            => [],
                    'missing_slots'    => [],
                    'replies'          => [],
                    'steps_executed'   => 0,
                    'last_error'       => null,
                ];
            }
        }

        $newRun = AiWorkflowRun::query()->create([
            'workflow_id'      => $workflow->id,
            'workflow_version' => $pinnedVersion,
            'correlation_type' => $input->correlationType,
            'correlation_id'   => $input->correlationId,
            'status'           => WorkflowRunStatus::Running->value,
            'current_node_id'  => null,
            'state_json'       => $this->stateManager->initialState(),
            'is_sandbox'       => $input->isSandbox,
            'is_shadow'        => $input->isShadow,
            'started_at'       => now(),
            'last_activity_at' => now(),
        ]);

        return $this->runner->run($newRun, $input);
    }

    /** INPUT: Sự kiện có ID/code/trigger. OUTPUT: Workflow; EXCEPTION: Không tìm thấy phiên bản sẵn sàng. */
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
