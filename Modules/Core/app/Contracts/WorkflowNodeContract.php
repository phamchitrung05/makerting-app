<?php

declare(strict_types=1);

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Chuẩn hóa bốn nhóm Node Workflow tại Core (Tầng 0).
 * =====================================================================
 * Kế thừa đầy đủ hai hợp đồng cũ, giữ nguyên chữ ký và metadata hiện có.
 * CÁC HÀM/METHOD TRONG FILE:
 * - groupKey(): Trả về nhóm Node chuẩn của Workflow V2.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Khai báo của bộ thực thi Node.
 * - OUTPUT: Nhóm Node và toàn bộ giao diện kế thừa.
 * =====================================================================
 */
interface WorkflowNodeContract extends WorkflowNodeExecutorContract, HasWorkflowNodeDefinitionContract
{
    public const GROUP_TRIGGER = 'trigger';

    public const GROUP_AI = 'ai';

    public const GROUP_PHP_LOGIC = 'php_logic';

    public const GROUP_FLOW_PAUSE = 'flow_pause';

    /**
     * CHỨC NĂNG: Cung cấp nhóm chuẩn để phân loại Node Workflow.
     * INPUT: Không có.
     * OUTPUT: Một trong các giá trị GROUP_* của hợp đồng.
     * SIDE EFFECT: Không có.
     */
    public function groupKey(): string;
}
