<?php

namespace Modules\OmniInbox\Ai\Rules;

use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc chính sách bán hàng chung & tình huống đặc biệt
 * (`SalesPolicyRule`) cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Biên dịch 2 nguồn cấu hình quản trị từ `OmniInboxConfigService`:
 * - `globalSalesInstructions()`: quy tắc giờ làm việc, chính sách báo giá,
 *   lưu ý chung áp dụng cho mọi hội thoại.
 * - `specialCaseScenarios()`: danh sách tình huống đặc biệt kèm điều kiện
 *   nhận biết và hướng dẫn xử lý linh hoạt theo văn phong.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority(): định danh `'sales_policy'` (ưu tiên 10).
 * - appliesTo(): luôn bật khi có ít nhất 1 cấu hình chỉ dẫn hoặc kịch bản.
 * - render(): xuất khối Markdown `### Chính sách bán hàng & Tình huống đặc biệt`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `OmniInboxConfigService`, `AgentRuleContextDto`.
 * - OUTPUT: Đoạn Markdown chỉ dẫn bán hàng & kịch bản hoặc `null` nếu trống.
 * =====================================================================
 */
class SalesPolicyRule implements AgentRuleContract
{
    public function __construct(
        protected readonly OmniInboxConfigService $config,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của quy tắc bán hàng chung.
     * INPUT: không. OUTPUT: string.
     */
    public function key(): string
    {
        return 'sales_policy';
    }

    /**
     * CHỨC NĂNG: Trả về độ ưu tiên cao nhất (10) để xuất hiện đầu khối quy tắc.
     * INPUT: không. OUTPUT: int.
     */
    public function priority(): int
    {
        return 10;
    }

    /**
     * CHỨC NĂNG: Chỉ áp dụng khi admin đã cấu hình chỉ dẫn chung hoặc ít nhất 1 kịch bản đặc biệt.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        return $this->config->globalSalesInstructions() !== null
            || $this->config->specialCaseScenarios() !== [];
    }

    /**
     * CHỨC NĂNG: Biên dịch chỉ dẫn bán hàng chung và danh sách tình huống đặc biệt thành Markdown.
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        $lines = [];

        if ($globalNotes = $this->config->globalSalesInstructions()) {
            $lines[] = $globalNotes;
        }

        $specialCases = $this->config->specialCaseScenarios();
        if ($specialCases !== []) {
            $lines[] = '#### Tình huống đặc biệt (áp dụng khi đúng ngữ cảnh hội thoại)';
            foreach ($specialCases as $case) {
                $cond = ($case['condition'] ?? '') !== '' ? " (Khi: {$case['condition']})" : '';
                $lines[] = "- **{$case['title']}**{$cond}: Dựa theo hướng dẫn sau để diễn đạt linh hoạt cho khớp văn phong: \"{$case['guidance']}\"";
            }
        }

        if ($lines === []) {
            return null;
        }

        return "### Chính sách bán hàng chung & Kịch bản đặc biệt\n" . implode("\n", $lines);
    }
}
