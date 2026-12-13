<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\AiAgentStudio\Contracts\StudioKnowledgeRepositoryContract;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Ai\Learning\ApprovedQaRepository;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.search_approved_qa` tra cứu các mẫu
 * hỏi-đáp đã duyệt trong `inbox_qa_examples` (qua `ApprovedQaRepository`)
 * hoặc fallback cặp hỏi-đáp đã ẩn danh PII từ hội thoại `won`/`resolved`.
 * =====================================================================
 *
 * Giúp Agent tham khảo câu trả lời chuẩn thực tế của shop trước khi phản hồi
 * khách hàng về giá, chất liệu, quy trình hoặc xử lý từ chối.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc tool theo Laravel AI SDK.
 * - execute(array $args, ?int $channelId): ủy quyền `ApprovedQaRepository` tra cứu & fallback.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`query`, `limit`) + tùy chọn `inbox_channel_id` từ context.
 * - OUTPUT: JSON `{ok, source, examples}` gồm danh sách cặp hỏi-đáp phù hợp.
 * =====================================================================
 */
class SearchApprovedQaTool implements StudioToolContract
{
    public const KEY = 'omni_inbox.search_approved_qa';

    public function __construct(
        protected readonly ?ApprovedQaRepository $repository = null,
        protected readonly ?StudioKnowledgeRepositoryContract $studioKnowledge = null,
    ) {}

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string ('omni_inbox.search_approved_qa').
     */
    public function key(): string
    {
        return self::KEY;
    }

    /**
     * CHỨC NĂNG: Trả về tên module sở hữu tool.
     * INPUT: không. OUTPUT: string ('omniinbox').
     */
    public function module(): string
    {
        return 'omniinbox';
    }

    /**
     * CHỨC NĂNG: Trả về nhãn tiếng Việt hiển thị trong AiAgentStudio.
     * INPUT: không. OUTPUT: string.
     */
    public function label(): string
    {
        return 'Tra cứu mẫu Hỏi-Đáp đã duyệt';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả chức năng tool giúp AI Agent biết khi nào nên tra cứu QA.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Tìm các tình huống hỏi-đáp tư vấn mẫu đã duyệt hoặc các cuộc hội thoại chốt đơn thành công trước đây tương tự câu hỏi khách hàng.';
    }

    /**
     * CHỨC NĂNG: Trả về quyền yêu cầu khi gọi tool (mặc định null).
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo Tool wrapper tương thích Laravel AI SDK.
     * =====================================================================
     *
     * INPUT:
     * - $context: AgentExecutionContextContract ngữ cảnh chạy Agent.
     *
     * OUTPUT:
     * - Tool: anonymous class định nghĩa `description()`, `handle()`, `schema()`.
     * =====================================================================
     */
    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SearchApprovedQaTool $owner,
                protected AgentExecutionContextContract $context,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all(), $this->context);
            }

            public function schema(JsonSchema $schema): array
            {
                return [
                    'query' => $schema->string()
                        ->required()
                        ->description('Từ khóa chủ đề hoặc câu hỏi khách vừa nhắn (vd: in tem nhãn, bảng giá, thời gian giao).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(10)
                        ->description('Số mẫu kết quả tối đa (mặc định 5).'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Tìm kiếm các mẫu hỏi-đáp đã duyệt theo từ khóa câu hỏi khách.
     * =====================================================================
     *
     * INPUT:
     * - $args: array{query: string, limit?: int} (giới hạn 1..10, mặc định 5).
     * - $contextOrChannelId: AgentExecutionContextContract|int|null ngữ cảnh chạy Agent hoặc ID kênh.
     *
     * OUTPUT:
     * - string: JSON danh sách ví dụ từ bảng `inbox_qa_examples` (ưu tiên) hoặc
     *   fallback ẩn danh PII từ các hội thoại `outcome = won` / `status = resolved`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract|int|null $contextOrChannelId = null): string
    {
        $query = trim((string) ($args['query'] ?? ''));
        $limit = max(1, min(10, (int) ($args['limit'] ?? 5)));

        if ($query === '') {
            return $this->encodeJson([
                'ok'       => true,
                'source'   => 'none',
                'examples' => [],
            ]);
        }

        $channelId = null;
        $domains = ApprovedQaRepository::DEFAULT_SEARCH_DOMAINS;
        if ($contextOrChannelId instanceof AgentExecutionContextContract) {
            $rawChannelId = $contextOrChannelId->variable('inbox_channel_id');
            $channelId = is_numeric($rawChannelId) && (int) $rawChannelId > 0 ? (int) $rawChannelId : null;
            $rawDomains = $contextOrChannelId->variable('allowed_knowledge_domains');
            if (is_array($rawDomains) && $rawDomains !== []) {
                $domains = array_values(array_filter(array_map('strval', $rawDomains)));
            }
        } elseif (is_int($contextOrChannelId) && $contextOrChannelId > 0) {
            $channelId = $contextOrChannelId;
        }

        $repo = $this->repository ?? app(ApprovedQaRepository::class);
        if ($this->studioKnowledge !== null) {
            $studioItems = $this->studioKnowledge->searchForDomains($query, $domains, ['qa', 'guideline'], $limit, $channelId, true);
            $approved = array_map(static fn (array $item): array => [
                'id'          => (int) $item['id'],
                'category'    => $item['category'],
                'source_type' => (string) ($item['source_type'] ?: 'manual'),
                'question'    => (string) $item['title_or_question'],
                'answer'      => (string) $item['content_or_answer'],
                'tags'        => is_array($item['tags'] ?? null) ? array_values($item['tags']) : [],
                'score'       => (float) $item['score'],
            ], $studioItems);
        } else {
            $approved = $repo->searchApproved($query, $limit, $channelId, true, $domains);
        }
        if ($approved !== []) {
            return $this->encodeJson([
                'ok'       => true,
                'source'   => 'inbox_qa_examples',
                'examples' => $approved,
            ]);
        }

        $fallback = $repo->searchFallbackFromConversations($query, $limit);

        return $this->encodeJson([
            'ok'       => true,
            'source'   => 'won_resolved_conversations',
            'examples' => $fallback,
        ]);
    }

    /**
     * CHỨC NĂNG: Mã hóa mảng kết quả tìm kiếm sang JSON UTF-8.
     * INPUT: array<string, mixed> $payload. OUTPUT: string JSON.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
