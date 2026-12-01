<?php

namespace Modules\AiAgentStudio\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter định nghĩa tiến trình chạy AI Agent (`ai_agent.run`)
 * đăng ký vào TaskCenter.
 * =====================================================================
 *
 * Khai báo nhãn, icon, phân nhóm AI, công thức đặt tiêu đề, đường dẫn
 * mở thẳng trang cấu hình Agent tương ứng và cây bước xử lý mặc định
 * cho Timeline Tree trên TaskRunDetailDialog.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - module()      : 'aiagentstudio'.
 * - taskType()    : 'ai_agent.run'.
 * - label()       : 'Chạy AI Agent'.
 * - icon()        : 'tabler-robot'.
 * - category()    : CATEGORY_AI ('ai').
 * - formatTitle() : 'Chạy Agent: {agent_name}'.
 * - detailRoute() : route chỉnh sửa Agent cụ thể hoặc danh sách Agent.
 * - steps()       : 4 bước vòng đời thực thi AI Agent.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : ngữ cảnh tạo tiến trình hoặc bản ghi SystemTaskRun.
 * - OUTPUT: metadata và cấu trúc Timeline Tree cho TaskCenter.
 * =====================================================================
 */
class StudioAgentTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'aiagentstudio';
    public const TASK_TYPE = 'ai_agent.run';

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã module sở hữu tiến trình.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function module(): string
    {
        return self::MODULE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Mã loại tác vụ chạy Agent.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Nhãn hiển thị tiếng Việt.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function label(): string
    {
        return 'Chạy AI Agent';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Icon Tabler đại diện cho AI Agent.
     * =====================================================================
     * INPUT: không. OUTPUT: string. SIDE EFFECT: không.
     */
    public function icon(): string
    {
        return 'tabler-robot';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Phân loại thuộc nhóm Tiến trình AI.
     * =====================================================================
     * INPUT: không. OUTPUT: string ('ai'). SIDE EFFECT: không.
     */
    public function category(): string
    {
        return self::CATEGORY_AI;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Định dạng tiêu đề chuẩn 'Chạy Agent: {tên agent}'.
     * =====================================================================
     * INPUT: array $context (đọc 'agent_name' | 'name' | 'title').
     * OUTPUT: string. SIDE EFFECT: không.
     */
    public function formatTitle(array $context = []): string
    {
        $name = trim((string) ($context['agent_name'] ?? $context['name'] ?? $context['title'] ?? ''));

        if ($name === '') {
            return $this->label();
        }

        return 'Chạy Agent: ' . Str::limit($name, 160, '');
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Trả route chỉnh sửa Agent cụ thể nếu có agent_id, ngược lại
     * mở danh sách AI Agent.
     * =====================================================================
     * INPUT: ?SystemTaskRun $task. OUTPUT: string|array. SIDE EFFECT: không.
     */
    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        if ($task !== null) {
            $meta = is_array($task->meta_json) ? $task->meta_json : [];
            $agentId = $meta['agent_id'] ?? ($task->taskable_type === 'ai_agent' ? $task->taskable_id : null);

            if ($agentId !== null && is_numeric($agentId)) {
                return [
                    'name' => 'admin-ai-agent-studio-agents-edit-id',
                    'params' => ['id' => (int) $agentId],
                ];
            }
        }

        return 'admin-ai-agent-studio-agents-list';
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Xây dựng 4 bước vòng đời thực thi AI Agent cho Timeline Tree.
     * =====================================================================
     * INPUT: SystemTaskRun $task. OUTPUT: array. SIDE EFFECT: không.
     */
    public function steps(SystemTaskRun $task): array
    {
        $meta = is_array($task->meta_json) ? $task->meta_json : [];
        if (! empty($meta['steps']) && is_array($meta['steps'])) {
            return array_values($meta['steps']);
        }

        $isQueued = $task->status === SystemTaskRun::STATUS_QUEUED;
        $isRunning = $task->status === SystemTaskRun::STATUS_RUNNING;
        [$finishStatus, $finishSubtitle] = $this->resolveFinalizeStep($task);
        $agentCode = (string) ($meta['agent_code'] ?? 'studio-agent');

        return [
            [
                'id' => 'queued',
                'title' => 'Khởi tạo phiên Agent',
                'subtitle' => "Xếp hàng thực thi trên queue ai-agent ({$agentCode}).",
                'status' => 'done',
                'time' => $this->formatStepTime($task->created_at),
                'icon' => 'tabler-inbox',
                'children' => [
                    [
                        'id' => 'queued-agent',
                        'title' => 'Mã Agent',
                        'value' => $agentCode,
                        'status' => 'done',
                        'time' => $this->formatStepTime($task->created_at),
                    ],
                ],
            ],
            [
                'id' => 'prepare',
                'title' => 'Nạp cấu hình, Skill & Tool',
                'subtitle' => $isQueued ? 'Chờ worker đồng bộ prompt & quyền gọi tool.' : 'Đã nạp system prompt, kỹ năng và bộ công cụ.',
                'status' => $isQueued ? 'processing' : 'done',
                'time' => $this->formatStepTime($task->started_at ?? $task->created_at),
                'icon' => 'tabler-puzzle',
                'children' => [
                    [
                        'id' => 'prepare-exec',
                        'title' => 'Phiên thực thi',
                        'value' => (string) ($meta['execution_id'] ?? $task->id),
                        'status' => $isQueued ? 'processing' : 'done',
                        'time' => '',
                    ],
                ],
            ],
            [
                'id' => 'execute',
                'title' => 'Suy luận LLM & gọi Tool',
                'subtitle' => (string) ($meta['last_message'] ?? ($isQueued ? 'Chờ gọi mô hình AI.' : "Đang xử lý ({$task->progress}%).")),
                'status' => $this->resolveExecuteStatus($task),
                'time' => $isRunning ? '' : $this->formatStepTime($task->started_at),
                'icon' => 'tabler-robot',
                'children' => [
                    [
                        'id' => 'execute-progress',
                        'title' => 'Tiến độ',
                        'value' => "{$task->progress}%",
                        'status' => $this->resolveExecuteStatus($task),
                        'time' => $this->formatStepTime($task->started_at),
                    ],
                ],
            ],
            [
                'id' => 'finalize',
                'title' => 'Tổng hợp phản hồi & lưu nhật ký',
                'subtitle' => $finishSubtitle,
                'status' => $finishStatus,
                'time' => $this->formatStepTime($task->completed_at),
                'icon' => 'tabler-circle-check',
                'children' => [
                    [
                        'id' => 'finalize-summary',
                        'title' => 'Trạng thái cuối',
                        'value' => $finishSubtitle,
                        'status' => $finishStatus,
                        'time' => $this->formatStepTime($task->completed_at),
                    ],
                ],
            ],
        ];
    }
}
