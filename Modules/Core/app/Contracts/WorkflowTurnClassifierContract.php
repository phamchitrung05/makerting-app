<?php

declare(strict_types=1);

namespace Modules\Core\Contracts;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Cung cấp hợp đồng phân loại chỉ thị @tag của chủ shop.
 * =====================================================================
 * Đặt tại Core (Tầng 0) để bên gọi và bên triển khai phụ thuộc vào hợp đồng,
 * không cần import lớp cụ thể từ module tầng trên.
 * CÁC HÀM/METHOD TRONG FILE:
 * - classifyOwnerSummonDirective(): Phân loại chỉ thị theo ngữ cảnh.
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT: Nội dung chỉ thị và ngữ cảnh phiên Workflow.
 * - OUTPUT: Quyết định điều phối và lý do.
 * =====================================================================
 */
interface WorkflowTurnClassifierContract
{
    public const DECISION_CONTINUE_WORKFLOW = 'continue_workflow';

    public const DECISION_DIRECT_AGENT_TAKEOVER = 'direct_agent_takeover';

    public const DECISION_PAUSE_FOR_HUMAN = 'pause_for_human';

    /**
     * CHỨC NĂNG: Phân loại chỉ thị chủ shop để chọn hướng xử lý lượt tiếp theo.
     * INPUT: $directiveText là chỉ thị; $context là ngữ cảnh phân loại.
     * OUTPUT: decision thuộc DECISION_* và reason giải thích quyết định.
     * SIDE EFFECT: Do bên triển khai quy định; hợp đồng không thực thi xử lý.
     *
     * @param  array<string, mixed>  $context
     * @return array{decision: string, reason: string}
     */
    public function classifyOwnerSummonDirective(string $directiveText, array $context = []): array;
}
