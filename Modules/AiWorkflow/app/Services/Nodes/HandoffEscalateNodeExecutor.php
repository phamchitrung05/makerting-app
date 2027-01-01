<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Enums\WorkflowRunStatus;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractFlowPauseNode;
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
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(), type(), executionMode(), defaultData().
 * - configSchema(), pausesExecution(), allowedSourceHandles(), validateData(), execute().
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình/ngữ cảnh Workflow → metadata hoặc kết quả bước.
 */
class HandoffEscalateNodeExecutor extends AbstractFlowPauseNode
{
    /** INPUT: Các dịch vụ phụ thuộc và tùy chọn. OUTPUT: Đối tượng sẵn sàng thực thi. */
    public function __construct(
        private readonly WorkflowStateInterpolator $interpolator,
    ) {}

    /** INPUT: Không có. OUTPUT: Mã node ổn định lưu trong graph_json. */
    public function type(): string
    {
        return WorkflowNodeType::HandoffEscalate->value;
    }

    /** INPUT: Không có. OUTPUT: Chế độ thực thi tương thích metadata cũ. */
    public function executionMode(): string
    {
        return 'php';
    }

    /** INPUT: Không có. OUTPUT: Cấu hình mặc định để tạo node mới. */
    public function defaultData(): array
    {
        return [
            'mode'   => 'escalate',
            'reason' => 'Quy trình chuyển nhân viên hỗ trợ.',
        ];
    }

    /** INPUT: Không có. OUTPUT: Schema cấu hình node cho Canvas. */
    public function configSchema(): array
    {
        return [
            ['key' => 'mode', 'type' => 'select', 'label' => 'Chế độ', 'options' => ['escalate', 'approval']],
            ['key' => 'reason', 'type' => 'text', 'label' => 'Lý do chuyển giao'],
            ['key' => 'reply_text', 'type' => 'textarea', 'label' => 'Tin nhắn phản hồi khách'],
            ['key' => 'approval_message', 'type' => 'textarea', 'label' => 'Nội dung trình duyệt'],
        ];
    }

    /** INPUT: Cấu hình node. OUTPUT: Chỉ tạm dừng khi chế độ là approval. */
    public function pausesExecution(array $data = []): bool
    {
        return strtolower(trim((string) ($data['mode'] ?? 'escalate'))) === 'approval';
    }

    /** INPUT: Cấu hình node. OUTPUT: Cổng duyệt/từ chối/timeout hoặc không có cổng khi kết thúc. */
    public function allowedSourceHandles(array $data = []): array
    {
        return $this->pausesExecution($data) ? ['approved', 'rejected', 'timeout'] : [];
    }

    /** INPUT: Cấu hình và cờ kiểm định chặt. OUTPUT: Lỗi khi mode không phải escalate hoặc approval. */
    public function validateData(array $data, bool $strict): array
    {
        $mode = array_key_exists('mode', $data) ? $data['mode'] : 'escalate';

        return is_string($mode) && in_array(strtolower(trim($mode)), ['escalate', 'approval'], true)
            ? []
            : [['code' => 'invalid_handoff_mode', 'message' => 'Chế độ chuyển giao chỉ nhận `escalate` hoặc `approval`.']];
    }

    /** INPUT: Node, state, sự kiện và ngữ cảnh. OUTPUT: DTO kết quả theo mode đã chuẩn hóa khoảng trắng/chữ hoa. */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto {
        $data = is_array($node['data'] ?? null) ? $node['data'] : [];
        $mode = strtolower(trim((string) ($data['mode'] ?? 'escalate')));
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
