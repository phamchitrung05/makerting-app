<?php

namespace Modules\AiWorkflow\Services\Nodes\Groups;

use Modules\AiWorkflow\Services\Nodes\AbstractWorkflowNodeExecutor;
use Modules\Core\Contracts\WorkflowNodeContract;
use Modules\Core\DTOs\WorkflowStepResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa node AI và kế thừa chính sách retry lỗi tạm thời.
 * CÁC HÀM/METHOD TRONG FILE:
 * - groupKey(), category(), executionMode(): metadata nhóm AI.
 * - resolveGatewayLastRunId(): đọc mã lượt AI nếu gateway hỗ trợ.
 * - routeErrorOrFail(): thống nhất kết quả lỗi khi có hoặc không có dây error.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): gateway/lỗi → mã lượt AI hoặc kết quả bước.
 * =====================================================================
 */
abstract class AbstractAiNode extends AbstractWorkflowNodeExecutor
{
    /** INPUT: Không có. OUTPUT: Nhóm AI. */
    public function groupKey(): string { return WorkflowNodeContract::GROUP_AI; }

    /** INPUT: Không có. OUTPUT: Danh mục AI. */
    public function category(): string { return self::CATEGORY_AI; }

    /** INPUT: Không có. OUTPUT: Chế độ LLM. */
    public function executionMode(): string { return 'llm'; }

    /** INPUT: Gateway có thể hỗ trợ lastRun. OUTPUT: Mã lượt AI gần nhất (int|string) hoặc null. */
    protected function resolveGatewayLastRunId(object $gateway): int|string|null
    {
        return method_exists($gateway, 'lastRun') ? $gateway->lastRun()?->id : null;
    }

    /** INPUT: Lỗi, cổng nối, output, patch và khóa lỗi. OUTPUT: DTO rẽ nhánh hoặc thất bại. */
    protected function routeErrorOrFail(string $message, array $wiredHandles, array $output = [], array $statePatch = [], string $errorStateKey = 'last_tool_error'): WorkflowStepResultDto
    {
        return in_array('error', $wiredHandles, true)
            ? WorkflowStepResultDto::succeeded(
                nextHandle: 'error',
                statePatch: array_merge($statePatch, [$errorStateKey => $message]),
                output: array_merge($output, ['routed_to_error_handle' => true, 'message' => $message]),
            )
            : WorkflowStepResultDto::failed($message, 'error', $output);
    }
}
