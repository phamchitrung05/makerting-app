<?php

namespace Modules\AiWorkflow\Services\Nodes\Groups;

use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\AbstractWorkflowNodeExecutor;
use Modules\AiWorkflow\Services\Nodes\Support\ReadOnlyToolPolicy;
use Modules\Core\Contracts\WorkflowNodeContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp hành vi chung cho node công cụ và logic PHP.
 * CÁC HÀM/METHOD TRONG FILE:
 * - groupKey(), executionMode(): định danh nhóm và chế độ PHP.
 * - interpolateArguments(): nội suy tham số theo state và sự kiện.
 * - isReadOnlyToolForShadow(): nhận diện công cụ an toàn cho chạy bóng.
 * - routeErrorOrFail(): chuyển lỗi sang cổng error hoặc dừng bước.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình, state → metadata/kết quả bước.
 * =====================================================================
 */
abstract class AbstractPhpLogicNode extends AbstractWorkflowNodeExecutor
{
    /** INPUT: Không có. OUTPUT: Nhóm logic PHP. */
    public function groupKey(): string { return WorkflowNodeContract::GROUP_PHP_LOGIC; }

    /** INPUT: Không có. OUTPUT: Chế độ PHP. */
    public function executionMode(): string { return 'php'; }

    /** INPUT: Bộ nội suy, giá trị thô, state và sự kiện. OUTPUT: Tham số đã nội suy. */
    protected function interpolateArguments(WorkflowStateInterpolator $interpolator, mixed $raw, array $state, WorkflowDispatchInputDto $input): mixed
    {
        return $interpolator->interpolate($raw, $interpolator->buildContextVariables($state, $input->messageText, $input->payload));
    }

    /** INPUT: Mã công cụ. OUTPUT: Có được chạy trong Shadow Mode hay không. */
    protected function isReadOnlyToolForShadow(string $toolKey): bool
    {
        return ReadOnlyToolPolicy::forShadow([trim($toolKey)]) !== [];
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
