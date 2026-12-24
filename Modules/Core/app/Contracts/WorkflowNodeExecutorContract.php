<?php

namespace Modules\Core\Contracts;

use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Contract chuẩn cho mọi bộ thực thi Node trong `AiWorkflow`.
 * =====================================================================
 *
 * Cho phép mở rộng thêm loại Node mới theo cơ chế plugin/registry mà không
 * phải sửa nhân điều phối `WorkflowGraphRunner`.
 * =====================================================================
 */
interface WorkflowNodeExecutorContract
{
    /**
     * Mã định danh loại Node (vd: `trigger`, `ai_router`, `collect_brief`, `tool_action`, `condition`...).
     */
    public function type(): string;

    /**
     * Nhãn tiếng Việt hiển thị trên Canvas & lịch sử bước chạy.
     */
    public function label(): string;

    /**
     * Chế độ thực thi của Node: `'php'` | `'llm'` | `'pause'`.
     */
    public function executionMode(): string;

    /**
     * Thực thi logic của 1 Node với trạng thái hiện tại của phiên chạy.
     *
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $context
     */
    public function execute(
        array $node,
        array $state,
        WorkflowDispatchInputDto $input,
        array $context = [],
    ): WorkflowStepResultDto;
}
