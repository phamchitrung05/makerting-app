<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Bộ thực thi `Handoff / Escalate / Approval Gate Node`
 * (Thuần PHP — `0 token`).
 * =====================================================================
 *
 * Hỗ trợ 2 chế độ:
 * 1. `mode = escalate` (mặc định): chuyển nhân viên xử lý & kết thúc phiên chạy ở trạng thái `escalated`.
 * 2. `mode = approval`: dừng phiên ở `waiting_approval` chờ chủ shop duyệt;
 *    khi được resume với `payload['approval_decision']` (`approved` | `rejected`)
 *    sẽ mở khóa đi tiếp theo cổng tương ứng.
 * =====================================================================
 */
class HandoffEscalateNodeExecutor extends AbstractWorkflowNodeExecutor
{
    public function __construct(
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    public function type(): string
    {
        return WorkflowNodeType::HandoffEscalate->value;
    }

    public function executionMode(): string
    {
        return 'php';
    }

    public function pausesExecution(array $data = []): bool
    {
        return true;
    }

    public function defaultData(): array
    {
        return [
            'mode'   => 'escalate',
            'reason' => 'Quy trình chuyển nhân viên hỗ trợ.',
        ];
    }

    public function configSchema(): array
    {
        return [
            ['key' => 'mode', 'type' => 'select', 'label' => 'Chế độ', 'options' => ['escalate', 'approval']],
            ['key' => 'reason', 'type' => 'text', 'label' => 'Lý do chuyển giao'],
            ['key' => 'reply_text', 'type' => 'textarea', 'label' => 'Tin nhắn phản hồi khách'],
            ['key' => 'approval_message', 'type' => 'textarea', 'label' => 'Nội dung trình duyệt'],
        ];
    }

    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $mode = (string) ($data['mode'] ?? 'escalate');
        $vars = $this->interpolator->buildContextVariables($state, $input->messageText, $input->payload);
        $isResumingThisNode = (bool) ($context['is_resuming_current_node'] ?? false);

        if ($mode === 'approval') {
            $decision = strtolower(trim((string) ($input->payload['approval_decision'] ?? '')));
            if ($isResumingThisNode && in_array($decision, ['approved', 'rejected'], true)) {
                return WorkflowStepResultDto::succeeded(
                    nextHandle: $decision,
                    statePatch: ['last_approval_decision' => $decision],
                    output: ['mode' => 'approval', 'decision' => $decision],
                );
            }

            $promptText = isset($data['approval_message'])
                ? (string) $this->interpolator->interpolate((string) $data['approval_message'], $vars)
                : null;
            $timeoutSec = isset($data['timeout_seconds']) && (int) $data['timeout_seconds'] > 0
                ? (int) $data['timeout_seconds']
                : null;

            return WorkflowStepResultDto::paused(
                pauseStatus: WorkflowStepResultDto::PAUSE_WAITING_APPROVAL,
                output: ['mode' => 'approval', 'waiting' => true],
                replyText: $promptText !== '' ? $promptText : null,
                timeoutSeconds: $timeoutSec,
            );
        }

        $reasonTemplate = (string) ($data['reason'] ?? 'Quy trình chuyển nhân viên hỗ trợ.');
        $reason = (string) $this->interpolator->interpolate($reasonTemplate, $vars);
        $replyTemplate = isset($data['reply_text']) ? (string) $data['reply_text'] : '';
        $replyText = $replyTemplate !== '' ? (string) $this->interpolator->interpolate($replyTemplate, $vars) : null;

        return WorkflowStepResultDto::succeeded(
            nextHandle: null,
            statePatch: [
                '_terminal_status' => WorkflowRunStatus::Escalated->value,
                'escalate_reason'  => $reason,
            ],
            output: [
                'mode'   => 'escalate',
                'reason' => $reason,
            ],
            replyText: $replyText,
        );
    }
}
