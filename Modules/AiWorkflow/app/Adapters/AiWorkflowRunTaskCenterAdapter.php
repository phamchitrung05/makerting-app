<?php

namespace Modules\AiWorkflow\Adapters;

use Illuminate\Support\Str;
use Modules\TaskCenter\Adapters\BaseTaskRunAdapter;
use Modules\TaskCenter\Models\SystemTaskRun;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Adapter TaskCenter ghi nhận cảnh báo khi phiên chạy thật
 * (`is_sandbox = false`) của `AiWorkflow` gặp sự cố thực thi (`failed`).
 * =====================================================================
 */
class AiWorkflowRunTaskCenterAdapter extends BaseTaskRunAdapter
{
    public const MODULE = 'aiworkflow';

    public const TASK_TYPE = 'workflow.run_failed';

    public function module(): string
    {
        return self::MODULE;
    }

    public function taskType(): string
    {
        return self::TASK_TYPE;
    }

    public function label(): string
    {
        return 'Phiên chạy AI Workflow gặp sự cố';
    }

    public function icon(): string
    {
        return 'tabler-binary-tree-2';
    }

    public function category(): string
    {
        return self::CATEGORY_NORMAL;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function formatTitle(array $context = []): string
    {
        $wfName = trim((string) ($context['workflow_name'] ?? 'AI Workflow'));
        $error = trim((string) ($context['error'] ?? ''));

        return $error !== ''
            ? Str::limit("Lỗi Workflow [{$wfName}]: {$error}", 120, '')
            : "Lỗi Workflow: {$wfName}";
    }

    public function detailRoute(?SystemTaskRun $task = null): string|array|null
    {
        $wfId = data_get($task?->meta, 'workflow_id');
        if (is_numeric($wfId) && (int) $wfId > 0) {
            return [
                'name'   => 'admin-ai-workflow-workflows-id-runs',
                'params' => ['id' => (int) $wfId],
            ];
        }

        return 'admin-ai-workflow-workflows';
    }
}
