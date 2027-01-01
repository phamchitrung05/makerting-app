<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractAiNode;
use Modules\AiWorkflow\Services\Nodes\Support\WorkflowToolInvocationRunner;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thực thi node ai_tool_action qua nhân gọi Tool dùng chung.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): ghép runner, giữ khả năng khởi tạo bằng bộ nội suy và state manager.
 * - type(), defaultData(), configSchema(), validateData(): metadata và kiểm định loại AI.
 * - execute(): ủy quyền gọi Tool với nội suy, quyền, Shadow và chống chạy trùng.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): node/state/sự kiện → DTO kết quả thực thi.
 * SIDE EFFECT: Runner gọi Tool; EXCEPTION: lỗi AI tạm thời ở lượt live được ném lại để Queue retry.
 * =====================================================================
 */
class AiToolActionNodeExecutor extends AbstractAiNode
{

    private readonly WorkflowToolInvocationRunner $toolRunner;

    /** INPUT: Bộ nội suy, state manager và runner tùy chọn. OUTPUT: Executor sẵn sàng. */
    public function __construct(
        WorkflowStateInterpolator $interpolator,
        ?WorkflowRunStateManager $stateManager = null,
        ?WorkflowToolInvocationRunner $toolRunner = null,
    ) {
        $this->toolRunner = $toolRunner ?? new WorkflowToolInvocationRunner($interpolator, $stateManager ?? new WorkflowRunStateManager());
    }

    /** INPUT: Không có. OUTPUT: Mã node lưu trong graph_json. */
    public function type(): string { return WorkflowNodeType::AiToolAction->value; }

    /** INPUT: Không có. OUTPUT: Cấu hình Tool mặc định. */
    public function defaultData(): array { return $this->toolRunner->defaultData(); }

    /** INPUT: Không có. OUTPUT: Schema cấu hình dành cho Tool AI. */
    public function configSchema(): array { return $this->toolRunner->configSchema(WorkflowCallableToolContract::KIND_AI); }

    /** INPUT: Cấu hình và mức kiểm định. OUTPUT: Danh sách lỗi loại Tool hoặc tham số. */
    public function validateData(array $data, bool $strict): array
    {
        return $this->toolRunner->validateData($data, $strict, WorkflowCallableToolContract::KIND_AI);
    }

    /**
     * INPUT: Node, state, sự kiện và ngữ cảnh chủ Workflow/cổng nối.
     * OUTPUT: DTO; SIDE EFFECT: Runner kiểm quyền rồi gọi Tool; EXCEPTION: lỗi AI tạm thời ở lượt live được ném lại để Queue retry.
     */
    public function execute(array $node, array $state, WorkflowDispatchInputDto $input, array $context = []): WorkflowStepResultDto
    {
        return $this->toolRunner->execute($node, $state, $input, $context, fn (Throwable $e): bool => $this->shouldPropagateTransientAiError($e, $input));
    }
}
