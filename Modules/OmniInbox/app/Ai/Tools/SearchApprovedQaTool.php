<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Enums\ConversationOutcome;
use Modules\OmniInbox\Enums\ConversationStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Models\InboxConversation;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.search_approved_qa` tra cứu các mẫu
 * hỏi-đáp đã duyệt trong `inbox_qa_examples` (nếu có) hoặc cặp hỏi-đáp từ
 * các hội thoại đã chốt đơn/đã xử lý để làm few-shot cho AI Agent.
 * =====================================================================
 *
 * Giúp Agent tham khảo câu trả lời chuẩn thực tế của shop trước khi phản hồi
 * khách hàng về giá, chất liệu, quy trình hoặc xử lý từ chối.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): bọc tool theo Laravel AI SDK.
 * - execute(array $args): truy vấn `inbox_qa_examples` (ưu tiên) hoặc fallback hội thoại `won`/`resolved`.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`query`, `limit`).
 * - OUTPUT: JSON `{ok, source, examples}` gồm danh sách cặp hỏi-đáp phù hợp.
 * =====================================================================
 */
class SearchApprovedQaTool implements StudioToolContract
{
    public const KEY = 'omni_inbox.search_approved_qa';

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

        return new class($owner) implements Tool
        {
            public function __construct(
                protected SearchApprovedQaTool $owner,
            ) {}

            public function description(): Stringable|string
            {
                return $this->owner->description();
            }

            public function handle(Request $request): Stringable|string
            {
                return $this->owner->execute($request->all());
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
     *
     * OUTPUT:
     * - string: JSON danh sách ví dụ từ bảng `inbox_qa_examples` (ưu tiên) hoặc
     *   fallback từ các hội thoại `outcome = won` / `status = resolved`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args): string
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

        if (Schema::hasTable('inbox_qa_examples')) {
            $rows = DB::table('inbox_qa_examples')
                ->where('is_approved', true)
                ->where(function ($sub) use ($query): void {
                    $sub->where('customer_question', 'like', "%{$query}%")
                        ->orWhere('staff_answer', 'like', "%{$query}%")
                        ->orWhere('category', 'like', "%{$query}%");
                })
                ->orderByDesc('id')
                ->limit($limit)
                ->get(['id', 'category', 'customer_question', 'staff_answer']);

            if ($rows->isNotEmpty()) {
                return $this->encodeJson([
                    'ok'       => true,
                    'source'   => 'inbox_qa_examples',
                    'examples' => $rows->map(static fn ($row): array => [
                        'id'       => $row->id,
                        'category' => $row->category,
                        'question' => $row->customer_question,
                        'answer'   => $row->staff_answer,
                    ])->values()->all(),
                ]);
            }
        }

        // Fallback Phase 2: tìm cặp hỏi-đáp từ các hội thoại đã chốt đơn / đã xử lý.
        $conversations = InboxConversation::query()
            ->where(function ($q): void {
                $q->where('outcome', ConversationOutcome::Won->value)
                    ->orWhere('status', ConversationStatus::Resolved->value);
            })
            ->whereHas('messages', static fn ($mq) => $mq->where('content', 'like', "%{$query}%"))
            ->with(['messages' => static fn ($mq) => $mq->orderBy('id')->limit(10)])
            ->orderByDesc('last_message_at')
            ->limit($limit)
            ->get();

        $examples = [];
        foreach ($conversations as $conv) {
            $inbound = $conv->messages->firstWhere('direction', MessageDirection::Inbound->value);
            $staffReply = $conv->messages->first(static fn ($m): bool => $m->direction === MessageDirection::Outbound->value
                && in_array($m->sender_type, [MessageSenderType::Staff->value, MessageSenderType::AiAuto->value], true)
                && trim((string) $m->content) !== '');

            if ($inbound !== null && $staffReply !== null) {
                $examples[] = [
                    'conversation_id' => $conv->id,
                    'outcome'         => $conv->outcome,
                    'question'        => (string) $inbound->content,
                    'answer'          => (string) $staffReply->content,
                ];
            }
        }

        return $this->encodeJson([
            'ok'       => true,
            'source'   => 'won_resolved_conversations',
            'examples' => $examples,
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
