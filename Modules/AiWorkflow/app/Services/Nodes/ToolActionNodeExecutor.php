<?php

namespace Modules\AiWorkflow\Services\Nodes;

use Modules\AiWorkflow\Enums\WorkflowNodeType;
use Modules\AiWorkflow\Services\Engine\WorkflowRunStateManager;
use Modules\AiWorkflow\Services\Engine\WorkflowStateInterpolator;
use Modules\AiWorkflow\Services\Nodes\Groups\AbstractPhpLogicNode;
use Modules\AiWorkflow\Services\Nodes\Support\WorkflowToolInvocationRunner;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\DTOs\WorkflowDispatchInputDto;
use Modules\Core\DTOs\WorkflowStepResultDto;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Thực thi node tool_action qua nhân gọi Tool dùng chung.
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(): ghép runner, giữ khả năng khởi tạo bằng bộ nội suy và state manager.
 * - type(), defaultData(), configSchema(), validateData(): metadata và kiểm định loại PHP.
 * - execute(): ủy quyền gọi Tool với nội suy, quyền, Shadow và chống chạy trùng.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): node/state/sự kiện → DTO kết quả thực thi.
 * SIDE EFFECT: Runner gọi Tool; EXCEPTION: lỗi Tool chuyển thành kết quả error theo hành vi cũ.
 * =====================================================================
 */
class ToolActionNodeExecutor extends AbstractPhpLogicNode
{
    public const IDEMPOTENCY_NONE = WorkflowToolInvocationRunner::IDEMPOTENCY_NONE;
    public const IDEMPOTENCY_PER_RUN = WorkflowToolInvocationRunner::IDEMPOTENCY_PER_RUN;
    public const IDEMPOTENCY_PER_BRIEF_VERSION = WorkflowToolInvocationRunner::IDEMPOTENCY_PER_BRIEF_VERSION;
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
    public function type(): string { return WorkflowNodeType::ToolAction->value; }

    /** INPUT: Không có. OUTPUT: Cấu hình Tool mặc định. */
    public function defaultData(): array { return $this->toolRunner->defaultData(); }

    /** INPUT: Không có. OUTPUT: Schema cấu hình dành cho Tool PHP. */
    public function configSchema(): array { return $this->toolRunner->configSchema(WorkflowCallableToolContract::KIND_PHP); }

    /** INPUT: Cấu hình và mức kiểm định. OUTPUT: Danh sách lỗi loại Tool hoặc tham số. */
    public function validateData(array $data, bool $strict): array
    {
        return $this->toolRunner->validateData($data, $strict, WorkflowCallableToolContract::KIND_PHP);
    }

    /**
     * INPUT: Node, state, sự kiện và ngữ cảnh chủ Workflow/cổng nối.
     * OUTPUT: DTO; SIDE EFFECT: Runner kiểm quyền rồi gọi Tool; EXCEPTION: lỗi Tool chuyển thành kết quả error theo hành vi cũ.
     */
    public function execute(array $node, array $state, WorkflowDispatchInputDto $input, array $context = []): WorkflowStepResultDto
    {
        return $this->toolRunner->execute($node, $state, $input, $context);
    }
}
