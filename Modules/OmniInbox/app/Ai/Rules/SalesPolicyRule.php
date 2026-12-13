<?php

namespace Modules\OmniInbox\Ai\Rules;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\OmniInbox\Contracts\AgentRuleContract;
use Modules\OmniInbox\DTOs\AgentRuleContextDto;
use Modules\OmniInbox\Services\OmniInboxConfigService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Quy tắc chính sách bán hàng chung & tình huống đặc biệt
 * (`SalesPolicyRule`) cho AI Agent OmniInbox.
 * =====================================================================
 *
 * Biên dịch 2 nguồn cấu hình quản trị từ `OmniInboxConfigService` và tự động
 * loại trùng với các quy tắc `knowledge_type = 'rule'` đã được `DynamicStudioAgent`
 * tiêm tự động từ Kho Tri thức chung `AiAgentStudio`:
 * - `globalSalesInstructions()`: quy tắc giờ làm việc, chính sách báo giá chung.
 * - `specialCaseScenarios()`: danh sách tình huống đặc biệt kèm điều kiện & hướng dẫn.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / priority()      : định danh `'sales_policy'` (ưu tiên 10).
 * - appliesTo()             : bật khi còn ít nhất 1 chỉ dẫn/kịch bản chưa trùng Studio.
 * - render()                : xuất khối Markdown đã lọc trùng với `rule` trên Studio.
 * - activeStudioSignatures(): lấy tập chữ ký chuẩn hóa các `rule` Studio đang hiệu lực.
 * - matchesStudioRule()     : kiểm tra 1 đoạn text/tiêu đề đã có trong Studio rule chưa.
 * =====================================================================
 */
class SalesPolicyRule implements AgentRuleContract
{
    /** @var list<string> */
    private const CONSULT_DOMAINS = ['chung_toan_shop', 'chuyen_mon_tu_van'];

    public function __construct(
        protected readonly OmniInboxConfigService $config,
        protected readonly ?StudioKnowledgeRepositoryContract $studioKnowledge = null,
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
     * CHỨC NĂNG: Chỉ áp dụng khi còn ít nhất 1 chỉ dẫn chung hoặc kịch bản chưa trùng với Studio `rule`.
     * INPUT: AgentRuleContextDto $context. OUTPUT: bool.
     */
    public function appliesTo(AgentRuleContextDto $context): bool
    {
        return $this->render($context) !== null;
    }

    /**
     * CHỨC NĂNG: Biên dịch chỉ dẫn bán hàng chung và tình huống đặc biệt (đã loại trùng Studio `rule`).
     * INPUT: AgentRuleContextDto $context. OUTPUT: ?string.
     */
    public function render(AgentRuleContextDto $context): ?string
    {
        $signatures = $this->activeStudioSignatures((int) $context->channel->id);
        $lines = [];

        $globalNotes = $this->config->globalSalesInstructions();
        if ($globalNotes !== null && ! $this->matchesStudioRule($globalNotes, $signatures)) {
            $lines[] = $globalNotes;
        }

        $specialCases = $this->config->specialCaseScenarios();
        $caseLines = [];
        foreach ($specialCases as $case) {
            if ($this->matchesStudioRule($case['title'], $signatures) || $this->matchesStudioRule($case['guidance'], $signatures)) {
                continue;
            }

            $cond = ($case['condition'] ?? '') !== '' ? " (Khi: {$case['condition']})" : '';
            $caseLines[] = "- **{$case['title']}**{$cond}: Dựa theo hướng dẫn sau để diễn đạt linh hoạt cho khớp văn phong: \"{$case['guidance']}\"";
        }

        if ($caseLines !== []) {
            $lines[] = '#### Tình huống đặc biệt (áp dụng khi đúng ngữ cảnh hội thoại)';
            $lines = array_merge($lines, $caseLines);
        }

        if ($lines === []) {
            return null;
        }

        return "### Chính sách bán hàng chung & Kịch bản đặc biệt\n" . implode("\n", $lines);
    }

    /**
     * CHỨC NĂNG: Lấy tập chữ ký chuẩn hóa từ các `rule` đang duyệt thuộc domain tư vấn trong `ai_agent_knowledge_items`.
     *
     * @return list<string>
     */
    protected function activeStudioSignatures(?int $channelId): array
    {
        if (! Schema::hasTable('ai_agent_knowledge_items')) {
            return [];
        }

        $repo = $this->studioKnowledge
            ?? (app()->bound(StudioKnowledgeRepositoryContract::class) ? app(StudioKnowledgeRepositoryContract::class) : null);

        if ($repo === null) {
            return [];
        }

        $rules = $repo->activeRulesForDomains(self::CONSULT_DOMAINS, $channelId, 50);
        $signatures = [];

        foreach ($rules as $entry) {
            foreach (['title', 'rule'] as $field) {
                $norm = $this->normalizeText((string) ($entry[$field] ?? ''));
                if ($norm !== '') {
                    $signatures[] = $norm;
                }
            }
        }

        return array_values(array_unique($signatures));
    }

    /**
     * CHỨC NĂNG: Kiểm tra nội dung hoặc tiêu đề có trùng với quy tắc đã tiêm từ `AiAgentStudio` hay không.
     *
     * @param  list<string>  $signatures
     */
    protected function matchesStudioRule(string $text, array $signatures): bool
    {
        if ($signatures === []) {
            return false;
        }

        $norm = $this->normalizeText($text);
        if ($norm === '') {
            return false;
        }

        foreach ($signatures as $sig) {
            if ($sig === $norm) {
                return true;
            }
            if (mb_strlen($norm, 'UTF-8') >= 12 && (str_contains($sig, $norm) || str_contains($norm, $sig))) {
                return true;
            }
        }

        return false;
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa chuỗi để so sánh trùng khớp không phụ thuộc hoa/thường và khoảng trắng thừa.
     */
    protected function normalizeText(string $text): string
    {
        $collapsed = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

        return Str::ascii(mb_strtolower($collapsed, 'UTF-8'));
    }
}
