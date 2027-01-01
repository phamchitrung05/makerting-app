<?php

namespace Modules\AiWorkflow\Services\Nodes\Groups;

use Modules\AiWorkflow\Services\Nodes\AbstractWorkflowNodeExecutor;
use Modules\Core\Contracts\WorkflowNodeContract;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa nhóm node kích hoạt chạy PHP, không neo chờ.
 * CÁC HÀM/METHOD TRONG FILE: groupKey(), category(), executionMode(),
 * pausesExecution(), allowedSourceHandles(): cung cấp metadata kích hoạt.
 * INPUT/OUTPUT CỦA CLASS (tổng thể): cấu hình node → nhóm và cổng out.
 * =====================================================================
 */
abstract class AbstractTriggerNode extends AbstractWorkflowNodeExecutor
{
    /** INPUT: Không có. OUTPUT: Nhóm kích hoạt. */
    public function groupKey(): string { return WorkflowNodeContract::GROUP_TRIGGER; }

    /** INPUT: Không có. OUTPUT: Danh mục kích hoạt. */
    public function category(): string { return self::CATEGORY_TRIGGER; }

    /** INPUT: Không có. OUTPUT: Chế độ PHP. */
    public function executionMode(): string { return 'php'; }

    /** INPUT: Cấu hình node. OUTPUT: Không tạm dừng. */
    public function pausesExecution(array $data = []): bool { return false; }

    /** INPUT: Cấu hình node. OUTPUT: Cổng out duy nhất. */
    public function allowedSourceHandles(array $data = []): array { return ['out']; }
}
