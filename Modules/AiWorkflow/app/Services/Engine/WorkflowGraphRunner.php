<?php

namespace Modules\AiWorkflow\Services\Engine;

use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Events\WorkflowRunStepUpdated;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\AiWorkflowVersionService;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\Core\Services\QuietHoursCalculator;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Động cơ thực thi đồ thị cốt lõi (`WorkflowGraphRunner` —
 * 100% Deterministic PHP, `0 token` điều hướng).
 * =====================================================================
 *
 * - Đọc sơ đồ từ snapshot `ai_workflow_versions` mà phiên chạy đang ghim.
 * - Duyệt từ `trigger` (phiên mới) hoặc đi tiếp từ `current_node_id` (khi `resume`).
 * - Cầu chì cứng `max_steps_per_tick` chống vòng lặp vô hạn.
 * - Ghi nhật ký chi tiết vào `ai_workflow_run_steps` và phát sự kiện Reverb.
 * =====================================================================
 */
class WorkflowGraphRunner
{
    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
        private readonly WorkflowChannelResponderRegistry $responderRegistry,
        private readonly AiWorkflowVersionService $versionService,
        private readonly QuietHoursCalculator $quietHours,
    ) {}

    /**
     * Chạy một lượt tiến triển (`tick`) trên `$run` cho đến khi kết thúc nhánh hoặc gặp Node tạm dừng.
     *
     * @return array<string, mixed>
     */
    public function run(AiWorkflowRun $run, WorkflowDispatchInputDto $input): array
    {
        $workflow = $run->relationLoaded('workflow') ? $run->workflow : AiWorkflow::withTrashed()->find($run->workflow_id);
        $graph = $this->resolveGraph($run, $workflow);
        $settings = $this->resolveSettings($run, $workflow);

        $maxSteps = max(1, min(50, (int) ($settings['max_steps_per_tick'] ?? config('aiworkflow.max_steps_per_tick', 15))));
        [$nodeMap, $outgoing] = $this->indexGraph($graph);

        if ($nodeMap === []) {
            return $this->failRun($run, 'Sơ đồ quy trình trống hoặc không có node hợp lệ.', []);
        }

        $state = is_array($run->state_json) ? $run->state_json : [];
        if ($input->messageText !== null && $input->messageText !== '') {
            $state['last_message'] = $input->messageText;
        }

        $isTimeoutTick = $input->triggerType === 'timeout';
        $originNodeIdBeforeTick = $run->current_node_id;
        $missingSlotsBeforeTick = is_array($run->missing_slots_json) ? $run->missing_slots_json : [];
        $reminderCountBeforeTick = (int) $run->reminder_count;

        $isResumingFirstStep = false;
        $currentNodeId = $this->resolveEntryNodeId($run, $nodeMap, $outgoing, $input, $isResumingFirstStep);
        if ($currentNodeId === null || ! isset($nodeMap[$currentNodeId])) {
            return $this->failRun($run, 'Không xác định được node bắt đầu hoặc node đang neo không còn trong phiên bản sơ đồ.', $state);
        }

        // Khách phản hồi hoặc sự kiện mới tới -> mở lại running, hủy đồng hồ timeout cũ (reset reminder_count nếu là tương tác thật).
        $run->update([
            'status'           => WorkflowRunStatus::Running->value,
            'timeout_at'       => null,
            'timeout_handle'   => null,
            'reminder_count'   => $isTimeoutTick ? $reminderCountBeforeTick : 0,
            'last_activity_at' => now(),
        ]);

        $stepSeq = (int) AiWorkflowRunStep::query()->where('run_id', $run->id)->max('step_no');
        $replies = [];
        $stepsExecuted = 0;

        while ($stepsExecuted < $maxSteps) {
            $stepsExecuted++;
            $node = $nodeMap[$currentNodeId];
            $nodeType = (string) ($node['type'] ?? '');
            $executor = $this->nodeRegistry->get($nodeType);

            if ($executor === null) {
                return $this->failRun($run, "Chưa đăng ký bộ thực thi cho loại node `{$nodeType}`.", $state, $replies, $stepsExecuted);
            }

            $wiredHandles = $this->extractWiredHandles($outgoing[$currentNodeId] ?? []);
            [$remindedTarget] = $this->resolveNextTarget($outgoing[$currentNodeId] ?? [], 'reminded');
            $startedAt = microtime(true);

            $result = $executor->execute($node, $state, $input, [
                'run_id'                   => (int) $run->id,
                'workflow_id'              => (int) $run->workflow_id,
                'workflow_owner_id'        => $workflow?->updated_by ?? $workflow?->created_by,
                'wired_handles'            => $wiredHandles,
                'is_resuming_current_node' => $isResumingFirstStep,
                'workflow_settings'        => $settings,
                'origin_node_id'           => $originNodeIdBeforeTick,
                'origin_node'              => $originNodeIdBeforeTick !== null ? ($nodeMap[$originNodeIdBeforeTick] ?? null) : null,
                'current_missing_slots'    => $missingSlotsBeforeTick,
                'reminder_count'           => (int) $run->reminder_count,
                'reminded_target'          => $remindedTarget,
            ]);
            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
            $isResumingFirstStep = false;

            $state = $this->mergeState($state, $result->statePatch);
            $this->collectAndDispatchReply($run, $input, $result, $settings, $replies);

            $nextNodeId = null;
            $takenHandle = null;
            if ($result->status === WorkflowStepResultDto::STATUS_SUCCEEDED && $result->nextHandle !== null) {
                [$nextNodeId, $takenHandle] = $this->resolveNextTarget($outgoing[$currentNodeId] ?? [], $result->nextHandle);
            }

            $stepRow = AiWorkflowRunStep::query()->create([
                'run_id'            => $run->id,
                'step_no'           => ++$stepSeq,
                'node_id'           => $currentNodeId,
                'node_type'         => $nodeType,
                'execution_mode'    => $executor->executionMode(),
                'status'            => $result->status,
                'input_json'        => [
                    'message' => $input->messageText,
                    'slots'   => $state['slots'] ?? [],
                ],
                'output_json'       => $result->output,
                'edge_handle_taken' => $takenHandle,
                'ai_execution_id'   => $result->aiExecutionId,
                'duration_ms'       => $durationMs,
                'error_message'     => $result->errorMessage,
                'created_at'        => now(),
            ]);

            $this->safeBroadcast($run, $stepRow);

            if ($result->status === WorkflowStepResultDto::STATUS_FAILED) {
                return $this->failRun($run, $result->errorMessage ?? "Node `{$currentNodeId}` thực thi thất bại.", $state, $replies, $stepsExecuted, $currentNodeId);
            }

            if ($result->status === WorkflowStepResultDto::STATUS_PAUSED) {
                $pauseStatus = $result->pauseStatus ?? WorkflowRunStatus::WaitingInput->value;
                $anchorNodeId = ($result->parkAtNodeId !== null && isset($nodeMap[$result->parkAtNodeId]))
                    ? $result->parkAtNodeId
                    : $currentNodeId;
                $anchorHandles = $this->extractWiredHandles($outgoing[$anchorNodeId] ?? []);
                $timeoutHandle = $result->timeoutHandle ?? 'timeout';

                $timeoutAt = null;
                if ($result->timeoutSeconds !== null && $result->timeoutSeconds > 0 && in_array($timeoutHandle, $anchorHandles, true)) {
                    $quietCfg = $this->resolveQuietHoursConfig($settings);
                    $timeoutAt = $this->quietHours->scheduleAfterDelay(now(), $result->timeoutSeconds, $quietCfg);
                }

                $run->update([
                    'status'             => $pauseStatus,
                    'current_node_id'    => $anchorNodeId,
                    'state_json'         => $state,
                    'missing_slots_json' => $result->missingSlots,
                    'reminder_count'     => $result->reminderCount ?? (int) $run->reminder_count,
                    'timeout_at'         => $timeoutAt,
                    'timeout_handle'     => $timeoutAt !== null ? $timeoutHandle : null,
                    'last_activity_at'   => now(),
                ]);

                return $this->formatSummary($run->fresh(), $replies, $stepsExecuted);
            }

            if (($state['_terminal_status'] ?? null) === WorkflowRunStatus::Escalated->value) {
                $reason = (string) ($state['escalate_reason'] ?? 'Chuyển nhân viên từ Workflow.');
                unset($state['_terminal_status']);

                if (! $input->isSandbox && $input->correlationId !== null) {
                    $this->responderRegistry->get($input->correlationType)?->escalate($input->correlationId, $reason, [
                        'workflow_id' => $run->workflow_id,
                        'run_id'      => $run->id,
                        'node_id'     => $currentNodeId,
                    ]);
                }

                $run->update([
                    'status'             => WorkflowRunStatus::Escalated->value,
                    'current_node_id'    => $currentNodeId,
                    'state_json'         => $state,
                    'missing_slots_json' => null,
                    'timeout_at'         => null,
                    'completed_at'       => now(),
                    'last_activity_at'   => now(),
                ]);

                return $this->formatSummary($run->fresh(), $replies, $stepsExecuted);
            }

            if ($nextNodeId === null) {
                $run->update([
                    'status'             => WorkflowRunStatus::Completed->value,
                    'current_node_id'    => $currentNodeId,
                    'state_json'         => $state,
                    'missing_slots_json' => null,
                    'timeout_at'         => null,
                    'completed_at'       => now(),
                    'last_activity_at'   => now(),
                ]);

                return $this->formatSummary($run->fresh(), $replies, $stepsExecuted);
            }

            $currentNodeId = $nextNodeId;
        }

        return $this->failRun(
            $run,
            "Vượt quá giới hạn an toàn {$maxSteps} bước liên tiếp trong 1 lượt thực thi.",
            $state,
            $replies,
            $stepsExecuted,
            $currentNodeId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveGraph(AiWorkflowRun $run, ?AiWorkflow $workflow): array
    {
        if ($run->workflow_version > 0) {
            $ver = $this->versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($ver !== null && is_array($ver->graph_json)) {
                return $ver->graph_json;
            }
        }

        return is_array($workflow?->graph_json) ? $workflow->graph_json : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveSettings(AiWorkflowRun $run, ?AiWorkflow $workflow): array
    {
        if ($run->workflow_version > 0) {
            $ver = $this->versionService->findVersion((int) $run->workflow_id, (int) $run->workflow_version);
            if ($ver !== null && is_array($ver->settings_json)) {
                return $ver->settings_json;
            }
        }

        return is_array($workflow?->settings_json) ? $workflow->settings_json : [];
    }

    /**
     * @param  array<string, mixed>  $graph
     * @return array{0: array<string, array<string, mixed>>, 1: array<string, list<array{target: string, handle: ?string}>>}
     */
    private function indexGraph(array $graph): array
    {
        $nodeMap = [];
        foreach (is_array($graph['nodes'] ?? null) ? $graph['nodes'] : [] as $node) {
            if (is_array($node) && isset($node['id']) && trim((string) $node['id']) !== '') {
                $nodeMap[trim((string) $node['id'])] = $node;
            }
        }

        $outgoing = [];
        foreach (is_array($graph['edges'] ?? null) ? $graph['edges'] : [] as $edge) {
            if (! is_array($edge)) {
                continue;
            }
            $src = trim((string) ($edge['source'] ?? ''));
            $tgt = trim((string) ($edge['target'] ?? ''));
            if ($src !== '' && $tgt !== '' && isset($nodeMap[$src], $nodeMap[$tgt])) {
                $handle = isset($edge['sourceHandle']) && $edge['sourceHandle'] !== ''
                    ? (string) $edge['sourceHandle']
                    : null;
                $outgoing[$src][] = ['target' => $tgt, 'handle' => $handle];
            }
        }

        return [$nodeMap, $outgoing];
    }

    /**
     * @param  array<string, array<string, mixed>>  $nodeMap
     * @param  array<string, list<array{target: string, handle: ?string}>>  $outgoing
     */
    private function resolveEntryNodeId(
        AiWorkflowRun $run,
        array $nodeMap,
        array $outgoing,
        WorkflowDispatchInputDto $input,
        bool &$isResumingFirstStep,
    ): ?string {
        if ($run->current_node_id !== null && isset($nodeMap[$run->current_node_id])) {
            $forcedHandle = isset($input->payload['force_edge_handle']) ? trim((string) $input->payload['force_edge_handle']) : '';
            if ($forcedHandle !== '') {
                [$target] = $this->resolveNextTarget($outgoing[$run->current_node_id] ?? [], $forcedHandle);

                return $target;
            }

            $isResumingFirstStep = true;

            return $run->current_node_id;
        }

        foreach ($nodeMap as $id => $node) {
            $nodeType = (string) ($node['type'] ?? '');
            if ($nodeType !== '' && $this->nodeRegistry->isTriggerType($nodeType)) {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param  list<array{target: string, handle: ?string}>  $edges
     * @return list<string>
     */
    private function extractWiredHandles(array $edges): array
    {
        $handles = [];
        foreach ($edges as $edge) {
            if ($edge['handle'] !== null) {
                $handles[] = $edge['handle'];
            }
        }

        return array_values(array_unique($handles));
    }

    /**
     * @param  list<array{target: string, handle: ?string}>  $edges
     * @return array{0: ?string, 1: ?string}
     */
    private function resolveNextTarget(array $edges, string $desiredHandle): array
    {
        foreach ($edges as $edge) {
            if ($edge['handle'] === $desiredHandle) {
                return [$edge['target'], $desiredHandle];
            }
        }

        if (count($edges) === 1 && $edges[0]['handle'] === null) {
            return [$edges[0]['target'], $desiredHandle];
        }

        return [null, null];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $patch
     * @return array<string, mixed>
     */
    private function mergeState(array $state, array $patch): array
    {
        foreach ($patch as $key => $value) {
            if ($key === 'slots' && is_array($value) && is_array($state['slots'] ?? null)) {
                $state['slots'] = array_merge($state['slots'], $value);
            } else {
                $state[$key] = $value;
            }
        }

        return $state;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  list<array<string, mixed>>  $replies
     */
    private function collectAndDispatchReply(
        AiWorkflowRun $run,
        WorkflowDispatchInputDto $input,
        WorkflowStepResultDto $result,
        array $settings,
        array &$replies,
    ): void {
        $hasText = $result->replyText !== null && trim($result->replyText) !== '';
        $hasAttachments = $result->attachments !== [];
        if (! $hasText && ! $hasAttachments) {
            return;
        }

        $text = $hasText ? trim((string) $result->replyText) : '';
        $effectiveDelivery = $result->deliveryMode ?? (string) ($settings['delivery_mode'] ?? 'auto');
        $isDraft = $effectiveDelivery === 'draft'
            || $result->pauseStatus === WorkflowStepResultDto::PAUSE_WAITING_APPROVAL;

        $replies[] = [
            'text'        => $text,
            'attachments' => $result->attachments,
            'mode'        => $isDraft ? 'draft' : 'sent',
        ];

        if ($input->isSandbox || $input->correlationId === null) {
            return;
        }

        $responder = $this->responderRegistry->get($input->correlationType);
        if ($responder === null) {
            return;
        }

        $meta = ['workflow_id' => $run->workflow_id, 'run_id' => $run->id];
        if ($isDraft) {
            $responder->saveDraftForApproval($input->correlationId, $text, $result->attachments, $meta);
        } else {
            $responder->sendReply($input->correlationId, $text, $result->attachments, $meta);
        }
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $replies
     * @return array<string, mixed>
     */
    private function failRun(
        AiWorkflowRun $run,
        string $errorMessage,
        array $state,
        array $replies = [],
        int $stepsExecuted = 0,
        ?string $nodeId = null,
    ): array {
        $run->update([
            'status'           => WorkflowRunStatus::Failed->value,
            'current_node_id'  => $nodeId ?? $run->current_node_id,
            'state_json'       => $state,
            'timeout_at'       => null,
            'last_error'       => $errorMessage,
            'completed_at'     => now(),
            'last_activity_at' => now(),
        ]);

        return $this->formatSummary($run->fresh(), $replies, $stepsExecuted);
    }

    /**
     * @param  list<array<string, mixed>>  $replies
     * @return array<string, mixed>
     */
    private function formatSummary(AiWorkflowRun $run, array $replies, int $stepsExecuted): array
    {
        return [
            'run_id'           => (int) $run->id,
            'workflow_id'      => (int) $run->workflow_id,
            'workflow_version' => (int) $run->workflow_version,
            'status'           => $run->status,
            'current_node_id'  => $run->current_node_id,
            'state'            => $run->state_json ?? [],
            'missing_slots'    => $run->missing_slots_json ?? [],
            'replies'          => $replies,
            'steps_executed'   => $stepsExecuted,
            'last_error'       => $run->last_error,
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function resolveQuietHoursConfig(array $settings): array
    {
        $defaults = is_array(config('aiworkflow.quiet_hours')) ? config('aiworkflow.quiet_hours') : [];
        $override = is_array($settings['quiet_hours'] ?? null) ? $settings['quiet_hours'] : [];

        return array_merge($defaults, $override);
    }

    private function safeBroadcast(AiWorkflowRun $run, AiWorkflowRunStep $step): void
    {
        try {
            broadcast(new WorkflowRunStepUpdated(
                workflowId: (int) $run->workflow_id,
                runId: (int) $run->id,
                payload: [
                    'run_id'            => (int) $run->id,
                    'step_no'           => (int) $step->step_no,
                    'node_id'           => $step->node_id,
                    'node_type'         => $step->node_type,
                    'execution_mode'    => $step->execution_mode,
                    'status'            => $step->status,
                    'edge_handle_taken' => $step->edge_handle_taken,
                    'duration_ms'       => (int) $step->duration_ms,
                ],
            ));
        } catch (Throwable) {
            // Không để lỗi kết nối Reverb làm gián đoạn luồng nghiệp vụ.
        }
    }
}
