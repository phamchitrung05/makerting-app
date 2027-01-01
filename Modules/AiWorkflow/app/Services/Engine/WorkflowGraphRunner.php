<?php

namespace Modules\AiWorkflow\Services\Engine;

use Modules\AiWorkflow\Adapters\AiWorkflowRunTaskCenterAdapter;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Events\WorkflowRunStepUpdated;
use Modules\AiWorkflow\Models\AiWorkflow;
use Modules\AiWorkflow\Models\AiWorkflowRun;
use Modules\AiWorkflow\Models\AiWorkflowRunStep;
use Modules\AiWorkflow\Registries\WorkflowChannelResponderRegistry;
use Modules\AiWorkflow\Services\Graph\WorkflowGraphNavigator;
use Modules\Core\Contracts\WorkflowNodeRegistryContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Modules\Core\Services\QuietHoursCalculator;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\TaskCenter\Contracts\TaskTrackerContract;
use Modules\TaskCenter\DTOs\CreateTaskRunDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Động cơ thực thi đồ thị cốt lõi (`WorkflowGraphRunner` —
 * 100% Deterministic PHP, `0 token` điều hướng).
 * =====================================================================
 *
 * - Ủy quyền lập chỉ mục & điều hướng node/handle cho `WorkflowGraphNavigator`.
 * - Duyệt từ `trigger` (phiên mới) hoặc đi tiếp từ `current_node_id` (khi `resume`).
 * - Cầu chì cứng `max_steps_per_tick` chống vòng lặp vô hạn.
 * - Ghi nhật ký chi tiết vào `ai_workflow_run_steps`, phát sự kiện Reverb và
 *   ghi nhận cảnh báo `TaskCenter` nếu phiên chạy thật gặp sự cố.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), run(): khởi tạo và thực thi tick, đóng phiên khi gặp lỗi bất ngờ.
 * - collectAndDispatchReply(), safeBroadcast(): phản hồi qua kênh và phát nhật ký.
 * - failRun(), restoreRunForTransientRetry(): ghi lỗi hoặc phục hồi tick có thể thử lại.
 * - formatSummary(), resolveQuietHoursConfig(): kết quả và cấu hình giờ yên lặng.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): run và sự kiện → summary; ghi run/steps, phản hồi live.
 * =====================================================================
 */
class WorkflowGraphRunner
{
    private readonly WorkflowRunStateManager $stateManager;

    private readonly WorkflowRunCancellationGuard $cancellationGuard;

    /** INPUT: Registry, navigator, giờ yên lặng và quản lý state/hủy. OUTPUT: Động cơ thực thi. */
    public function __construct(
        private readonly WorkflowNodeRegistryContract $nodeRegistry,
        private readonly WorkflowChannelResponderRegistry $responderRegistry,
        private readonly WorkflowGraphNavigator $navigator,
        private readonly QuietHoursCalculator $quietHours,
        ?WorkflowRunStateManager $stateManager = null,
        ?WorkflowRunCancellationGuard $cancellationGuard = null,
    ) {
        $this->stateManager = $stateManager ?? new WorkflowRunStateManager();
        $this->cancellationGuard = $cancellationGuard ?? new WorkflowRunCancellationGuard();
    }

    /**
     * Chạy một lượt tiến triển (`tick`) trên `$run` cho đến khi kết thúc nhánh hoặc gặp Node tạm dừng.
     * INPUT: Run và sự kiện. OUTPUT: Summary; SIDE EFFECT: ghi bước, phản hồi và giữ khay ảnh khi debounce bỏ gửi.
     * EXCEPTION: Lỗi AI tạm thời được phục hồi rồi ném lại; lỗi khác đóng run và ghi bước thất bại.
     *
     * @return array<string, mixed>
     */
    public function run(AiWorkflowRun $run, WorkflowDispatchInputDto $input): array
    {
        $workflow = $run->relationLoaded('workflow') ? $run->workflow : AiWorkflow::withTrashed()->find($run->workflow_id);
        $graph = $this->navigator->resolveGraph($run, $workflow);
        $settings = $this->navigator->resolveSettings($run, $workflow);

        $maxSteps = max(1, min(50, (int) ($settings['max_steps_per_tick'] ?? config('aiworkflow.max_steps_per_tick', 15))));
        [$nodeMap, $outgoing] = $this->navigator->indexGraph($graph);

        if ($nodeMap === []) {
            return $this->failRun($run, $workflow, 'Sơ đồ quy trình trống hoặc không có node hợp lệ.', []);
        }

        $state = $this->stateManager->normalize(is_array($run->state_json) ? $run->state_json : []);
        if ($input->messageText !== null && $input->messageText !== '') {
            $state['last_message'] = $input->messageText;
        }

        // Luôn cập nhật snapshot danh tính Agent kênh mới nhất (nếu có truyền vào ở lượt resume/sandbox)
        $incomingAgent = array_filter([
            'agent_code'         => isset($input->payload['channel_agent_code']) ? trim((string) $input->payload['channel_agent_code']) : null,
            'persona_name'       => isset($input->payload['ai_persona_name']) ? trim((string) $input->payload['ai_persona_name']) : null,
            'writing_profile_id' => isset($input->payload['writing_profile_id']) && is_numeric($input->payload['writing_profile_id'])
                ? (int) $input->payload['writing_profile_id']
                : null,
            'visual_style_id'    => isset($input->payload['visual_style_id']) && is_numeric($input->payload['visual_style_id'])
                ? (int) $input->payload['visual_style_id']
                : null,
            'channel_name'       => isset($input->payload['channel_name']) ? trim((string) $input->payload['channel_name']) : null,
        ], static fn (mixed $v): bool => $v !== null && $v !== '');
        if ($incomingAgent !== []) {
            $state['channel_agent'] = array_merge(
                is_array($state['channel_agent'] ?? null) ? $state['channel_agent'] : [],
                $incomingAgent,
            );
        }

        $isTimeoutTick = $input->triggerType === 'timeout';
        $statusBeforeTick = (string) $run->status;
        $stateBeforeTick = is_array($run->state_json) ? $run->state_json : [];
        $originNodeIdBeforeTick = $run->current_node_id;
        $missingSlotsBeforeTick = is_array($run->missing_slots_json) ? $run->missing_slots_json : [];
        $reminderCountBeforeTick = (int) $run->reminder_count;
        $timeoutAtBeforeTick = $run->timeout_at;
        $timeoutHandleBeforeTick = $run->timeout_handle;

        $isResumingFirstStep = false;
        $currentNodeId = $this->navigator->resolveEntryNodeId($run, $nodeMap, $outgoing, $input, $isResumingFirstStep);
        if ($currentNodeId === null || ! isset($nodeMap[$currentNodeId])) {
            return $this->failRun($run, $workflow, 'Không xác định được node bắt đầu hoặc node đang neo không còn trong phiên bản sơ đồ.', $state);
        }

        if (! $this->cancellationGuard->updateUnlessCancelled($run, [
            'status'           => WorkflowRunStatus::Running->value,
            'timeout_at'       => null,
            'timeout_handle'   => null,
            'reminder_count'   => $isTimeoutTick ? $reminderCountBeforeTick : 0,
            'last_activity_at' => now(),
        ])) {
            return $this->formatSummary($run->fresh() ?? $run, [], 0);
        }

        $stepSeq = (int) AiWorkflowRunStep::query()->where('run_id', $run->id)->max('step_no');
        $replies = [];
        $stepsExecuted = 0;

        while ($stepsExecuted < $maxSteps) {
            $stepsExecuted++;
            $node = $nodeMap[$currentNodeId];
            $nodeType = (string) ($node['type'] ?? '');
            $startedAt = microtime(true);
            $executionMode = 'php';
            try {
                $executor = $this->nodeRegistry->get($nodeType);

                if ($executor === null) {
                    return $this->failRun($run, $workflow, "Chưa đăng ký bộ thực thi cho loại node `{$nodeType}`.", $state, $replies, $stepsExecuted, $currentNodeId, stepContext: ['node_type' => $nodeType]);
                }

                $wiredHandles = $this->navigator->extractWiredHandles($outgoing[$currentNodeId] ?? []);
                [$remindedTarget] = $this->navigator->resolveNextTarget($outgoing[$currentNodeId] ?? [], 'reminded');
                $executionMode = $executor->executionMode();

                $result = $executor->execute($node, $state, $input, [
                    'run_id'                   => (int) $run->id,
                    'workflow_id'              => (int) $run->workflow_id,
                    'workflow_owner_id'        => $workflow?->updated_by ?? $workflow?->created_by,
                    'workflow_is_system'       => (bool) ($workflow?->is_system ?? false),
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

                $pendingBeforeStep = $this->stateManager->pendingAttachments($state);
                $state = $this->stateManager->mergePatch($state, $result->statePatch);
                $cancelledBeforeReply = $this->cancellationGuard->isCancelled($run);
                if ($cancelledBeforeReply && $isTimeoutTick) {
                    return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
                }

                $replySkipReason = $this->collectAndDispatchReply($run, $input, $result, $settings, $replies);
                if ($replySkipReason === 'debounce_superseded_after_llm') {
                    $state[WorkflowRunStateManager::KEY_PENDING_ATTACHMENTS] = $this->stateManager->mergeUniqueAttachments(
                        $pendingBeforeStep, $this->stateManager->pendingAttachments($state),
                    );
                }
                if ($cancelledBeforeReply || $this->cancellationGuard->isCancelled($run)) {
                    return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
                }

                $nextNodeId = null;
                $takenHandle = null;
                if ($result->status === WorkflowStepResultDto::STATUS_SUCCEEDED && $result->nextHandle !== null) {
                    [$nextNodeId, $takenHandle] = $this->navigator->resolveNextTarget($outgoing[$currentNodeId] ?? [], $result->nextHandle);
                }

                $stepRow = AiWorkflowRunStep::query()->create([
                    'run_id'            => $run->id,
                    'step_no'           => ++$stepSeq,
                    'node_id'           => $currentNodeId,
                    'node_type'         => $nodeType,
                    'execution_mode'    => $executionMode,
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
                    return $this->failRun($run, $workflow, $result->errorMessage ?? "Node `{$currentNodeId}` thực thi thất bại.", $state, $replies, $stepsExecuted, $currentNodeId, stepRecorded: true);
                }

                if ($result->status === WorkflowStepResultDto::STATUS_PAUSED) {
                    $pauseStatus = $result->pauseStatus ?? WorkflowRunStatus::WaitingInput->value;
                    $anchorNodeId = ($result->parkAtNodeId !== null && isset($nodeMap[$result->parkAtNodeId]))
                        ? $result->parkAtNodeId
                        : $currentNodeId;
                    $anchorHandles = $this->navigator->extractWiredHandles($outgoing[$anchorNodeId] ?? []);
                    $timeoutHandle = $result->timeoutHandle ?? 'timeout';

                    $timeoutAt = null;
                    if (! $input->isShadow && $replySkipReason !== 'human_intervened_after_llm' && ! $this->stateManager->isFollowupOptedOut($state) && $result->timeoutSeconds !== null && $result->timeoutSeconds > 0 && in_array($timeoutHandle, $anchorHandles, true)) {
                        $timeoutAt = $this->quietHours->scheduleAfterDelay(now(), $result->timeoutSeconds, $this->resolveQuietHoursConfig($settings));
                    }

                    $this->cancellationGuard->updateUnlessCancelled($run, [
                        'status'             => $pauseStatus,
                        'current_node_id'    => $anchorNodeId,
                        'state_json'         => $state,
                        'missing_slots_json' => $result->missingSlots,
                        'reminder_count'     => $result->reminderCount ?? (int) $run->reminder_count,
                        'timeout_at'         => $timeoutAt,
                        'timeout_handle'     => $timeoutAt !== null ? $timeoutHandle : null,
                        'last_activity_at'   => now(),
                    ]);

                    return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
                }

                if (($state['_terminal_status'] ?? null) === WorkflowRunStatus::Escalated->value) {
                    $reason = (string) ($state['escalate_reason'] ?? 'Chuyển nhân viên từ Workflow.');
                    unset($state['_terminal_status']);

                    $escalatedUpdated = $this->cancellationGuard->updateUnlessCancelled($run, [
                        'status'             => WorkflowRunStatus::Escalated->value,
                        'current_node_id'    => $currentNodeId,
                        'state_json'         => $state,
                        'missing_slots_json' => null,
                        'timeout_at'         => null,
                        'completed_at'       => now(),
                        'last_activity_at'   => now(),
                    ]);

                    if ($escalatedUpdated && ! $input->isSandbox && ! $input->isShadow && $input->correlationId !== null) {
                        $this->responderRegistry->get($input->correlationType)?->escalate($input->correlationId, $reason, [
                            'workflow_id' => $run->workflow_id,
                            'run_id'      => $run->id,
                            'node_id'     => $currentNodeId,
                        ]);
                    }

                    return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
                }

                if ($nextNodeId === null) {
                    $this->cancellationGuard->updateUnlessCancelled($run, [
                        'status'             => WorkflowRunStatus::Completed->value,
                        'current_node_id'    => $currentNodeId,
                        'state_json'         => $state,
                        'missing_slots_json' => null,
                        'timeout_at'         => null,
                        'completed_at'       => now(),
                        'last_activity_at'   => now(),
                    ]);

                    return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
                }

                $currentNodeId = $nextNodeId;
            } catch (AiGatewayException $e) {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $canRetryTick = ! $input->isSandbox
                    && ! $input->isShadow
                    && ! $isTimeoutTick
                    && $e->isTransient()
                    && $replies === [];

                if ($canRetryTick) {
                    $stepRow = AiWorkflowRunStep::query()->create([
                        'run_id'            => $run->id,
                        'step_no'           => ++$stepSeq,
                        'node_id'           => $currentNodeId,
                        'node_type'         => $nodeType,
                        'execution_mode'    => $executionMode,
                        'status'            => WorkflowStepResultDto::STATUS_FAILED,
                        'input_json'        => [
                            'message' => $input->messageText,
                            'slots'   => $state['slots'] ?? [],
                        ],
                        'output_json'       => [
                            'transient_retry' => true,
                            'error_code'      => $e->errorCode(),
                        ],
                        'edge_handle_taken' => null,
                        'ai_execution_id'   => null,
                        'duration_ms'       => $durationMs,
                        'error_message'     => 'Lỗi AI tạm thời (sẽ thử lại): ' . $e->getMessage(),
                        'created_at'        => now(),
                    ]);
                    $this->safeBroadcast($run, $stepRow);

                    $this->restoreRunForTransientRetry(
                        run: $run,
                        statusBeforeTick: $statusBeforeTick,
                        originNodeIdBeforeTick: $originNodeIdBeforeTick,
                        stateBeforeTick: $stateBeforeTick,
                        missingSlotsBeforeTick: $missingSlotsBeforeTick,
                        reminderCountBeforeTick: $reminderCountBeforeTick,
                        timeoutAtBeforeTick: $timeoutAtBeforeTick,
                        timeoutHandleBeforeTick: $timeoutHandleBeforeTick,
                        errorMessage: $e->getMessage(),
                    );

                    throw $e;
                }

                return $this->failRun(
                    $run,
                    $workflow,
                    'Lỗi AI Gateway tại node `' . $currentNodeId . '`: ' . $e->getMessage(),
                    $state,
                    $replies,
                    $stepsExecuted,
                    $currentNodeId,
                    stepContext: ['node_type' => $nodeType, 'execution_mode' => $executionMode, 'duration_ms' => $durationMs],
                );
            } catch (Throwable $e) {
                return $this->failRun(
                    $run, $workflow, $e->getMessage(), $state, $replies, $stepsExecuted, $currentNodeId,
                    stepContext: ['node_type' => $nodeType, 'execution_mode' => $executionMode,
                        'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000)],
                );
            }
        }

        return $this->failRun(
            $run,
            $workflow,
            "Vượt quá giới hạn an toàn {$maxSteps} bước liên tiếp trong 1 lượt thực thi.",
            $state,
            $replies,
            $stepsExecuted,
            $currentNodeId,
        );
    }

    /**
     * CHỨC NĂNG: Thu thập phản hồi từ bước node và đẩy sang Channel Responder (kèm metadata chốt an toàn).
     * INPUT: Run, sự kiện, kết quả và cấu hình. OUTPUT: Lý do bỏ gửi; SIDE EFFECT: gửi/lưu nháp chỉ ở live.
     *
     * @param  array<string, mixed>  $settings
     * @param  list<array<string, mixed>>  $replies
     * @return ?string Lý do bị chặn gửi (`debounce_superseded_after_llm` | `human_intervened_after_llm` | ...), hoặc `null`.
     */
    private function collectAndDispatchReply(
        AiWorkflowRun $run,
        WorkflowDispatchInputDto $input,
        WorkflowStepResultDto $result,
        array $settings,
        array &$replies,
    ): ?string {
        $hasText = $result->replyText !== null && trim($result->replyText) !== '';
        $hasAttachments = $result->attachments !== [];
        if (! $hasText && ! $hasAttachments) {
            return null;
        }

        $text = $hasText ? trim((string) $result->replyText) : '';
        $effectiveDelivery = $result->deliveryMode ?? (string) ($settings['delivery_mode'] ?? 'auto');
        $forceDraftOnly = (bool) ($input->payload['force_draft_only'] ?? false);
        $isDraft = $forceDraftOnly
            || $effectiveDelivery === 'draft'
            || $result->pauseStatus === WorkflowStepResultDto::PAUSE_WAITING_APPROVAL;

        $responder = (! $input->isSandbox && ! $input->isShadow && $input->correlationId !== null)
            ? $this->responderRegistry->get($input->correlationType)
            : null;
        if ($responder === null) {
            $replies[] = ['text' => $text, 'attachments' => $result->attachments, 'mode' => $input->isShadow ? 'shadow' : ($isDraft ? 'draft' : 'sent')];

            return null;
        }

        $meta = array_filter([
            'workflow_id'             => (int) $run->workflow_id,
            'run_id'                  => (int) $run->id,
            'writing_profile_id'      => $input->payload['writing_profile_id'] ?? null,
            'visual_style_id'         => $input->payload['visual_style_id'] ?? null,
            'reply_window_open'       => $input->payload['reply_window_open'] ?? null,
            'reply_window_reason'     => $input->payload['reply_window_reason'] ?? null,
            'ai_execution_id'         => $result->aiExecutionId,
            'pause_status'            => $result->pauseStatus,
            'is_timeout_followup'     => $input->triggerType === 'timeout',
            'force_draft'             => $isDraft,
            'expected_debounce_token' => $input->payload['expected_debounce_token'] ?? null,
            'double_check_after_llm'  => $input->payload['double_check_after_llm'] ?? null,
            'initiated_manual_draft'  => $input->payload['initiated_manual_draft'] ?? null,
        ], static fn (mixed $v): bool => $v !== null);

        $dispatchRes = $isDraft
            ? $responder->saveDraftForApproval($input->correlationId, $text, $result->attachments, $meta)
            : $responder->sendReply($input->correlationId, $text, $result->attachments, $meta);

        $dispatchStatus = is_array($dispatchRes) ? (string) ($dispatchRes['status'] ?? '') : '';
        $actualMode = match ($dispatchStatus) {
            'auto_sent'   => 'sent',
            'draft_saved' => 'draft',
            'skipped'     => 'skipped',
            default       => $isDraft ? 'draft' : 'sent',
        };
        $skipReason = $actualMode === 'skipped'
            ? (is_array($dispatchRes) && isset($dispatchRes['reason']) ? (string) $dispatchRes['reason'] : 'responder_skipped')
            : null;

        $replies[] = array_filter([
            'text'        => $text,
            'attachments' => $result->attachments,
            'mode'        => $actualMode,
            'reason'      => $skipReason,
        ], static fn (mixed $v): bool => $v !== null);

        return $skipReason;
    }

    /**
     * INPUT: Run, lỗi, state và ngữ cảnh bước. OUTPUT: Summary failed; SIDE EFFECT: ghi bước lỗi nếu chưa ghi, báo TaskCenter live.
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $replies
     * @return array<string, mixed>
     */
    private function failRun(
        AiWorkflowRun $run,
        ?AiWorkflow $workflow,
        string $errorMessage,
        array $state,
        array $replies = [],
        int $stepsExecuted = 0,
        ?string $nodeId = null,
        bool $stepRecorded = false,
        array $stepContext = [],
    ): array {
        if (! $this->cancellationGuard->updateUnlessCancelled($run, [
            'status'           => WorkflowRunStatus::Failed->value,
            'current_node_id'  => $nodeId ?? $run->current_node_id,
            'state_json'       => $state,
            'timeout_at'       => null,
            'timeout_handle'   => null,
            'last_error'       => $errorMessage,
            'completed_at'     => now(),
            'last_activity_at' => now(),
        ])) {
            return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
        }

        if (! $stepRecorded) {
            $step = AiWorkflowRunStep::query()->create([
                'run_id' => $run->id,
                'step_no' => (int) AiWorkflowRunStep::query()->where('run_id', $run->id)->max('step_no') + 1,
                'node_id' => $nodeId ?? $run->current_node_id ?? 'workflow',
                'node_type' => $stepContext['node_type'] ?? 'unknown',
                'execution_mode' => $stepContext['execution_mode'] ?? 'php',
                'status' => WorkflowStepResultDto::STATUS_FAILED,
                'input_json' => ['message' => $state['last_message'] ?? null, 'slots' => $state['slots'] ?? []],
                'output_json' => [], 'duration_ms' => $stepContext['duration_ms'] ?? 0,
                'error_message' => $errorMessage, 'created_at' => now(),
            ]);
            $this->safeBroadcast($run, $step);
        }

        if (! $run->is_sandbox && ! $run->is_shadow && app()->bound(TaskTrackerContract::class)) {
            try {
                /** @var TaskTrackerContract $tracker */
                $tracker = app(TaskTrackerContract::class);
                $adapter = new AiWorkflowRunTaskCenterAdapter();
                $task = $tracker->create(new CreateTaskRunDto(
                    dedupeKey: "aiworkflow:run_failed:{$run->id}:" . now()->format('YmdHi'),
                    module: AiWorkflowRunTaskCenterAdapter::MODULE,
                    taskType: AiWorkflowRunTaskCenterAdapter::TASK_TYPE,
                    title: $adapter->formatTitle([
                        'workflow_name' => $workflow?->name ?? ('Workflow #' . $run->workflow_id),
                        'error'         => $errorMessage,
                    ]),
                    taskableType: AiWorkflowRun::class,
                    taskableId: (string) $run->id,
                    meta: [
                        'workflow_id' => (int) $run->workflow_id,
                        'run_id'      => (int) $run->id,
                        'node_id'     => $nodeId ?? $run->current_node_id,
                        'error'       => $errorMessage,
                    ],
                ));
                $tracker->fail($task->id, 'workflow_run_failed', $errorMessage);
            } catch (Throwable) {
                // Không làm gián đoạn phản hồi nếu TaskCenter chưa migrate trong test cô lập.
            }
        }

        return $this->formatSummary($run->fresh() ?? $run, $replies, $stepsExecuted);
    }

    /**
     * CHỨC NĂNG: Khôi phục trạng thái neo trước tick khi gặp lỗi AI tạm thời trên luồng live
     * (chưa gửi tin nhắn nào ra khách) để `ProcessInboundDebounceJob` có thể retry lại sạch sẽ:
     * - Phiên đang `waiting_input`/`waiting_approval`: trả về đúng node & trạng thái neo cũ.
     * - Phiên mới tinh vừa tạo: hủy sạch (`cancelled`) để tránh để lại zombie `running`.
     * INPUT: Snapshot trước tick và lỗi. OUTPUT: Không có; SIDE EFFECT: phục hồi hoặc hủy run cho queue thử lại.
     *
     * @param  array<string, mixed>  $stateBeforeTick
     * @param  list<string>  $missingSlotsBeforeTick
     */
    private function restoreRunForTransientRetry(
        AiWorkflowRun $run,
        string $statusBeforeTick,
        ?string $originNodeIdBeforeTick,
        array $stateBeforeTick,
        array $missingSlotsBeforeTick,
        int $reminderCountBeforeTick,
        mixed $timeoutAtBeforeTick,
        ?string $timeoutHandleBeforeTick,
        string $errorMessage,
    ): void {
        $wasPaused = in_array($statusBeforeTick, [
            WorkflowRunStatus::WaitingInput->value,
            WorkflowRunStatus::WaitingApproval->value,
        ], true) && $originNodeIdBeforeTick !== null;

        if ($wasPaused) {
            $this->cancellationGuard->updateUnlessCancelled($run, [
                'status'             => $statusBeforeTick,
                'current_node_id'    => $originNodeIdBeforeTick,
                'state_json'         => $stateBeforeTick,
                'missing_slots_json' => $missingSlotsBeforeTick !== [] ? $missingSlotsBeforeTick : null,
                'reminder_count'     => $reminderCountBeforeTick,
                'timeout_at'         => $timeoutAtBeforeTick,
                'timeout_handle'     => $timeoutHandleBeforeTick,
                'last_error'         => $errorMessage,
                'last_activity_at'   => now(),
            ]);

            return;
        }

        $run->update([
            'status'           => WorkflowRunStatus::Cancelled->value,
            'current_node_id'  => null,
            'timeout_at'       => null,
            'timeout_handle'   => null,
            'last_error'       => 'Tạm hủy để thử lại do lỗi AI tạm thời: ' . $errorMessage,
            'completed_at'     => now(),
            'last_activity_at' => now(),
        ]);
    }

    /**
     * INPUT: Run, phản hồi và số bước. OUTPUT: Summary cho dispatcher/API.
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
     * INPUT: Cấu hình Workflow. OUTPUT: Cấu hình giờ yên lặng sau khi gộp mặc định.
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function resolveQuietHoursConfig(array $settings): array
    {
        $defaults = is_array(config('aiworkflow.quiet_hours')) ? config('aiworkflow.quiet_hours') : [];
        $override = is_array($settings['quiet_hours'] ?? null) ? $settings['quiet_hours'] : [];

        return array_merge($defaults, $override);
    }

    /** INPUT: Run và bước đã ghi. OUTPUT: Không có; SIDE EFFECT: phát event, bỏ qua lỗi kết nối broadcast. */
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
