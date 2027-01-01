<?php

namespace Modules\AiWorkflow\Services\Nodes\Groups;

use Modules\AiWorkflow\Services\Nodes\AbstractWorkflowNodeExecutor;
use Modules\Core\Contracts\WorkflowNodeContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa nhóm node neo chờ và chuyển giao Workflow.
 * CÁC HÀM/METHOD TRONG FILE:
 * - groupKey(), executionMode(), pausesExecution(): metadata nhóm chờ.
 * - resolveTimeoutSeconds(): chỉ chấp nhận thời gian chờ dương.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình → metadata và timeout hoặc null.
 * =====================================================================
 */
abstract class AbstractFlowPauseNode extends AbstractWorkflowNodeExecutor
{
    /** INPUT: Không có. OUTPUT: Nhóm chờ/chuyển giao. */
    public function groupKey(): string { return WorkflowNodeContract::GROUP_FLOW_PAUSE; }

    /** INPUT: Không có. OUTPUT: Chế độ neo chờ mặc định. */
    public function executionMode(): string { return 'pause'; }

    /** INPUT: Cấu hình node. OUTPUT: Có khả năng tạm dừng. */
    public function pausesExecution(array $data = []): bool { return true; }

    /** INPUT: Cấu hình, khóa timeout và mặc định. OUTPUT: Số giây dương; null tắt chờ. */
    protected function resolveTimeoutSeconds(array $data, string $key = 'timeout_seconds', ?int $default = null): ?int
    {
        $seconds = array_key_exists($key, $data) ? (int) $data[$key] : $default;

        return $seconds !== null && $seconds > 0 ? $seconds : null;
    }
}
