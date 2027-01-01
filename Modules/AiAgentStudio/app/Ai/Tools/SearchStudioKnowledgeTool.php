<?php

namespace Modules\AiAgentStudio\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\AiAgentStudio\Enums\KnowledgeDomain;
use Modules\AiAgentStudio\Enums\KnowledgeType;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\Core\Contracts\WorkflowCallableToolContract;
use Modules\Core\Traits\ExposesWorkflowToolSchema;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `studio.search_knowledge` cho phép AI Agent tra cứu
 * Kho Tri thức chung (`ai_agent_knowledge_items`) khóa cứng theo phạm vi
 * `allowed_knowledge_domains` được cấp trên từng Agent.
 * =====================================================================
 *
 * Dùng chung cho mọi Agent trong hệ thống (`sales_consultant`, `visual_style`,
 * `seo`, `writer`, ...) để tra câu hỏi mẫu (`qa`) và hướng dẫn chuẩn (`guideline`)
 * mà không bao giờ rò rỉ dữ liệu ngoài nhóm domain đã phân quyền.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - workflowExecutionKind() / workflowCategoryLabel(): phân loại Workflow.
 * - workflowFieldsSchema(): schema chung cho Canvas và SDK.
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc Tool chuẩn Laravel AI SDK.
 * - execute(array $args, ?AgentExecutionContextContract $context): tra cứu có khóa domain.
 * - resolveAllowedDomains(): đọc `allowed_knowledge_domains` từ context hoặc fallback an toàn.
 * - resolveSearchTypes(): chuẩn hóa tham số lọc `qa` / `guideline` / `rule`.
 * - resolveRepository(): lấy `StudioKnowledgeRepositoryContract` từ Container khi cần.
 * - encodeJson(): mã hóa JSON UTF-8 an toàn cho LLM đọc.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`query`, `types`, `limit`) + `$context` chứa `allowed_knowledge_domains`.
 * - OUTPUT: JSON `{ok, domains, count, items}` các mục tri thức phù hợp đã duyệt.
 * =====================================================================
 * - __construct() / toolType() / impactLevel(): khởi tạo và metadata Tool.
 * - Adapter SDK: __construct() / description() / handle() / schema(): nối SDK với Tool.
 */
class SearchStudioKnowledgeTool implements StudioToolContract, HasToolMetadataContract, WorkflowCallableToolContract
{
    use ExposesWorkflowToolSchema;

    public const KEY = 'studio.search_knowledge';

    /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $repository. OUTPUT: void. */
    public function __construct(
        protected readonly ?StudioKnowledgeRepositoryContract $repository = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string ('studio.search_knowledge').
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu tool.
     * INPUT: không. OUTPUT: string ('aiagentstudio').
     */
    public function module(): string
    {
        return 'aiagentstudio';
    }

    /**
     * CHỨC NĂNG: Trả về nhãn hiển thị tiếng Việt trong Studio.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Tra cứu Kho Tri thức Studio';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả chức năng tool giúp LLM biết khi nào cần tra cứu.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tra cứu các mẫu Hỏi-Đáp (QA) và Hướng dẫn nghiệp vụ (Guideline) đã duyệt thuộc nhóm tri thức được cấp cho Agent.';
    }

    /**
     * CHỨC NĂNG: Trả về quyền yêu cầu khi gọi tool (runtime tool mở cho Agent đã được gắn tool).
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại tool dùng chung (`generic`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_GENERIC;
    }

    /** CHỨC NĂNG: Mức tác động chỉ đọc (`read`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /** CHỨC NĂNG: Khai báo cách chạy Tool trong Workflow. INPUT: không. OUTPUT: php hoặc ai. */
    public function workflowExecutionKind(): string
    {
        return WorkflowCallableToolContract::KIND_PHP;
    }

    /** CHỨC NĂNG: Gom nhóm Tool trên Workflow Canvas. INPUT: không. OUTPUT: nhãn tiếng Việt. */
    public function workflowCategoryLabel(): string
    {
        return 'Dữ liệu & Tri thức';
    }

    /** CHỨC NĂNG: Khai báo trường dùng chung cho Workflow và SDK. INPUT: không. OUTPUT: danh sách schema trường. */
    public function workflowFieldsSchema(): array
    {
        return [
            ['key' => 'query', 'type' => 'text', 'label' => 'Câu hỏi / Từ khóa tra cứu', 'required' => true, 'placeholder' => '{{ message }}', 'description' => 'Từ khóa chủ đề hoặc câu hỏi cần tra cứu trong kho tri thức (vd: in tem vỡ, quy cách xuất file, chính sách đổi trả).'],
            ['key' => 'types', 'type' => 'select', 'label' => 'Loại tri thức', 'default' => 'qa,guideline', 'options' => [['value' => 'qa,guideline', 'label' => 'Hỏi đáp & Hướng dẫn'], ['value' => 'qa', 'label' => 'Chỉ Hỏi-đáp (QA)'], ['value' => 'guideline', 'label' => 'Chỉ Hướng dẫn'], ['value' => 'all', 'label' => 'Tất cả']], 'description' => 'Loại tri thức muốn lọc: "qa", "guideline", "qa,guideline" hoặc "all". Mặc định "qa,guideline".'],
            ['key' => 'limit', 'type' => 'integer', 'label' => 'Số kết quả tối đa (1-10)', 'default' => 5, 'description' => 'Số mục tri thức tối đa trả về (1..10, mặc định 5).'],
        ];
    }

    /**
     * CHỨC NĂNG: Bọc Tool tương thích Laravel AI SDK kèm `AgentExecutionContextContract`.
     * INPUT: AgentExecutionContextContract $context. OUTPUT: Tool.
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        /** CHỨC NĂNG: Adapter SDK cho Tool. INPUT: Tool và context. OUTPUT: schema, mô tả và kết quả thực thi. */
        return new class($owner, $context) implements Tool
        {
            /** CHỨC NĂNG: Khởi tạo Tool với các phụ thuộc và ngữ cảnh được truyền vào. INPUT: $owner, $context. OUTPUT: void. */
            public function __construct(
                protected SearchStudioKnowledgeTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            /** CHỨC NĂNG: Cung cấp mô tả Tool cho Admin và SDK. INPUT: không. OUTPUT: Stringable|string. */
            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            /** CHỨC NĂNG: Chuyển tham số SDK và ngữ cảnh sang Tool nghiệp vụ. INPUT: $request. OUTPUT: Stringable|string. */
            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            /** CHỨC NĂNG: Dựng schema SDK từ trường Workflow và giữ ràng buộc riêng. INPUT: $schema. OUTPUT: array. */
            public function schema(JsonSchema $schema): array
            {
                $props = $this->owner->buildSdkSchemaFromWorkflowFields($schema);
                $props['limit']->min(1)->max(10);

                return $props;
            }
        };
    }

    /**
     * CHỨC NĂNG: Thực thi tra cứu tri thức khóa cứng theo `allowed_knowledge_domains` của Agent.
     * INPUT: array<string, mixed> $args, ?AgentExecutionContextContract $context.
     * OUTPUT: string (JSON).
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, ?AgentExecutionContextContract $context = null): string
    {
        $query = trim((string) ($args['query'] ?? ''));
        $limit = max(1, min(10, (int) ($args['limit'] ?? 5)));
        $domains = $this->resolveAllowedDomains($context);
        $types = $this->resolveSearchTypes($args['types'] ?? null);

        if ($query === '') {
            return $this->encodeJson([
                'ok'      => true,
                'domains' => $domains,
                'count'   => 0,
                'items'   => [],
            ]);
        }

        $channelScopeRaw = $context?->variable('inbox_channel_id');
        $channelScopeId = is_numeric($channelScopeRaw) && (int) $channelScopeRaw > 0
            ? (int) $channelScopeRaw
            : null;

        $items = $this->resolveRepository()->searchForDomains(
            query: $query,
            domains: $domains,
            types: $types,
            limit: $limit,
            channelScopeId: $channelScopeId,
            incrementUsage: true,
        );

        return $this->encodeJson([
            'ok'      => true,
            'domains' => $domains,
            'types'   => $types,
            'count'   => count($items),
            'items'   => $items,
        ]);
    }

    /**
     * CHỨC NĂNG: Lấy phạm vi tri thức được cấp cho Agent. INPUT: $context. OUTPUT: array.
     * CHỨC NĂNG: Lấy danh sách domain được cấp phép từ ngữ cảnh (mặc định `chung_toan_shop`).
     *
     * @return list<string>
     */
    protected function resolveAllowedDomains(?AgentExecutionContextContract $context): array
    {
        $raw = $context?->variable('allowed_knowledge_domains');
        $valid = KnowledgeDomain::values();
        $clean = [];

        if (is_array($raw)) {
            foreach ($raw as $domain) {
                $val = trim((string) $domain);
                if ($val !== '' && in_array($val, $valid, true)) {
                    $clean[] = $val;
                }
            }
        }

        $clean = array_values(array_unique($clean));

        return $clean !== [] ? $clean : [KnowledgeDomain::ChungToanShop->value];
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa các loại tri thức cần tra cứu. INPUT: $rawTypes. OUTPUT: array.
     * CHỨC NĂNG: Chuẩn hóa tham số `types` đầu vào (mặc định `['qa', 'guideline']`).
     *
     * @return list<string>
     */
    protected function resolveSearchTypes(mixed $rawTypes): array
    {
        $default = [KnowledgeType::Qa->value, KnowledgeType::Guideline->value];
        $raw = trim((string) ($rawTypes ?? ''));
        if ($raw === '') {
            return $default;
        }

        if (strtolower($raw) === 'all') {
            return KnowledgeType::values();
        }

        $parts = array_map(static fn (string $p): string => strtolower(trim($p)), explode(',', $raw));
        $valid = KnowledgeType::values();
        $filtered = array_values(array_unique(array_filter(
            $parts,
            static fn (string $t): bool => $t !== '' && in_array($t, $valid, true),
        )));

        return $filtered !== [] ? $filtered : $default;
    }

    /**
     * CHỨC NĂNG: Lazy resolve `StudioKnowledgeRepositoryContract` từ Service Container.
     * INPUT: không. OUTPUT: StudioKnowledgeRepositoryContract.
     */
    protected function resolveRepository(): StudioKnowledgeRepositoryContract
    {
        return $this->repository ?? app(StudioKnowledgeRepositoryContract::class);
    }

    /**
     * CHỨC NĂNG: Mã hóa kết quả thành JSON UTF-8. INPUT: $payload. OUTPUT: string.
     * CHỨC NĂNG: Mã hóa payload JSON UTF-8 an toàn.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
