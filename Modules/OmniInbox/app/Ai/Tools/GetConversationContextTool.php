<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\OmniInboxConfigService;
use Stringable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.get_conversation_context` cho AI Agent
 * đọc thông tin CRM khách hàng, ngữ cảnh trang/kênh và lịch sử tin nhắn.
 * =====================================================================
 *
 * Đăng ký qua `RegisterAiStudio`, giúp Agent tư vấn tra cứu sâu hơn thông tin
 * khách hàng (`phone`, `email`, `address`, `notes`), tags, `context_json` và
 * tối đa 50 tin nhắn gần nhất của cuộc hội thoại hiện tại.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - key() / module() / label() / description() / requiredPermission(): metadata tool.
 * - toSdkTool(AgentExecutionContextContract $context): tạo Tool wrapper cho Laravel AI SDK.
 * - execute(array $args, AgentExecutionContextContract $context): truy vấn DB và trả JSON ngữ cảnh.
 * - encodeJson(array $payload): mã hóa JSON UTF-8 an toàn.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$args` (`inbox_conversation_id`, `limit`) + execution context.
 * - OUTPUT: JSON thông tin hội thoại, kênh, khách hàng, tags và danh sách tin nhắn.
 * =====================================================================
 */
class GetConversationContextTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'omni_inbox.get_conversation_context';

    /**
     * CHỨC NĂNG: Trả về mã định danh duy nhất của tool.
     * INPUT: không. OUTPUT: string ('omni_inbox.get_conversation_context').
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
        return 'Đọc ngữ cảnh hội thoại Inbox';
    }

    /**
     * CHỨC NĂNG: Trả về mô tả chức năng tool cho AI Agent.
     * INPUT: không. OUTPUT: string.
     */
    public function description(): string
    {
        return 'Đọc thông tin khách hàng (tên, SĐT, ghi chú), kênh chat, nhãn phân loại, context_json và tin nhắn của cuộc hội thoại OmniInbox (hỗ trợ lấy N tin cuối tới 200 tin, truy xuất đích danh theo message_ids hoặc tìm kiếm theo keyword).';
    }

    /**
     * CHỨC NĂNG: Trả về quyền yêu cầu khi thực thi tool (mặc định null).
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return null;
    }

    /** CHỨC NĂNG: Phân loại tool nghiệp vụ riêng module (`specific`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_SPECIFIC;
    }

    /** CHỨC NĂNG: Mức tác động chỉ đọc (`read`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_READ;
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Khởi tạo Tool wrapper chuẩn Laravel AI SDK.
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
                protected GetConversationContextTool $owner,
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
                    'inbox_conversation_id' => $schema->integer()
                        ->min(1)
                        ->description('ID cuộc hội thoại cần đọc (bỏ trống sẽ lấy đúng hội thoại hiện tại đang xử lý).'),
                    'limit' => $schema->integer()
                        ->min(1)
                        ->max(200)
                        ->description('Số lượng tin nhắn gần nhất (hoặc tối đa khi tìm theo keyword) cần lấy, tối đa 200.'),
                    'message_ids' => $schema->array()
                        ->items($schema->integer()->min(1))
                        ->description('Danh sách ID tin nhắn cũ cần đọc đích danh (ví dụ [527] khi thấy "(trả lời tin #527)" ngoài cửa sổ hiện tại).'),
                    'keyword' => $schema->string()
                        ->description('Từ khóa cần tìm kiếm trong toàn bộ lịch sử tin nhắn & mô tả ảnh của hội thoại (vd: "giá ly", "8x6").'),
                ];
            }
        };
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Truy vấn chi tiết hội thoại, CRM khách hàng và N tin nhắn cuối.
     * =====================================================================
     *
     * INPUT:
     * - $args: array{inbox_conversation_id?: int, limit?: int}
     * - $context: AgentExecutionContextContract cung cấp ID hội thoại mặc định.
     *
     * OUTPUT:
     * - string: JSON chứa `conversation` (channel, contact, tags, messages theo thứ tự thời gian)
     *   hoặc JSON lỗi `missing_conversation_id` / `not_found`.
     * =====================================================================
     *
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $convId = (int) ($args['inbox_conversation_id'] ?? $context->variable('inbox_conversation_id') ?? 0);
        if ($convId <= 0) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'missing_conversation_id',
                'message' => 'Không xác định được ID cuộc hội thoại OmniInbox.',
            ]);
        }

        $conversation = InboxConversation::query()
            ->with(['channel:id,name,platform,default_ai_mode', 'contact', 'tags'])
            ->find($convId);

        if ($conversation === null) {
            return $this->encodeJson([
                'ok'      => false,
                'error'   => 'not_found',
                'message' => "Không tìm thấy hội thoại #{$convId}.",
            ]);
        }

        $defaultLimit = app(OmniInboxConfigService::class)->maxHistoryMessages();
        $limit = max(1, min(200, (int) ($args['limit'] ?? $defaultLimit)));
        $requestedIds = $this->normalizeMessageIds($args['message_ids'] ?? null);
        $keyword = trim((string) ($args['keyword'] ?? ''));

        if ($requestedIds !== []) {
            $fetched = $conversation->messages()
                ->reorder()
                ->whereIn('id', $requestedIds)
                ->orderBy('id')
                ->get();
        } elseif ($keyword !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $keyword);
            $like = "%{$escaped}%";
            $fetched = $conversation->messages()
                ->reorder()
                ->where(static function (Builder $q) use ($like): void {
                    $q->where('content', 'like', $like)
                        ->orWhere('attachments_json', 'like', $like);
                })
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse()
                ->values();
        } else {
            $fetched = $conversation->messages()
                ->reorder()
                ->orderByDesc('id')
                ->limit($limit)
                ->get()
                ->reverse()
                ->values();
        }

        $presentIds = $fetched->pluck('id')->map(static fn ($id): int => (int) $id)->all();
        $missingReplyIds = $fetched->pluck('reply_to_message_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->reject(static fn (int $id): bool => in_array($id, $presentIds, true))
            ->values()
            ->all();

        $quotedRows = $missingReplyIds !== []
            ? InboxMessage::query()
                ->where('conversation_id', $conversation->id)
                ->whereIn('id', $missingReplyIds)
                ->orderBy('id')
                ->get()
                ->map(fn (InboxMessage $m): array => $this->formatMessageRow($m))
                ->values()
                ->all()
            : [];

        $messages = $fetched
            ->map(fn (InboxMessage $m): array => $this->formatMessageRow($m))
            ->values()
            ->all();

        return $this->encodeJson([
            'ok'           => true,
            'conversation' => [
                'id'                    => $conversation->id,
                'status'                => $conversation->status,
                'ai_mode'               => $conversation->ai_mode,
                'outcome'               => $conversation->outcome,
                'needs_human_attention' => (bool) $conversation->needs_human_attention,
                'escalation_reason'     => $conversation->escalation_reason,
                'context'               => $conversation->context_json ?? [],
                'channel'               => [
                    'id'       => $conversation->channel?->id,
                    'name'     => $conversation->channel?->name,
                    'platform' => $conversation->channel?->platform,
                ],
                'contact' => [
                    'id'           => $conversation->contact?->id,
                    'display_name' => $conversation->contact?->display_name,
                    'phone'        => $conversation->contact?->phone,
                    'email'        => $conversation->contact?->email,
                    'address'      => $conversation->contact?->address,
                    'notes'        => $conversation->contact?->notes,
                ],
                'tags'            => $conversation->tags->pluck('name')->values()->all(),
                'messages'        => $messages,
                'quoted_messages' => $quotedRows,
            ],
        ]);
    }

    /**
     * CHỨC NĂNG: Chuẩn hóa danh sách ID tin nhắn cần tra cứu đích danh (tối đa 20 ID).
     *
     * @return list<int>
     */
    protected function normalizeMessageIds(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = array_map('trim', explode(',', $raw));
        }

        if (! is_array($raw)) {
            return [];
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($item): int => is_numeric($item) ? (int) $item : 0, $raw),
            static fn (int $id): bool => $id > 0,
        )));

        return array_slice($ids, 0, 20);
    }

    /**
     * CHỨC NĂNG: Định dạng 1 tin nhắn trả về JSON cho LLM (kèm `reply_to_message_id`).
     *
     * @return array<string, mixed>
     */
    protected function formatMessageRow(InboxMessage $m): array
    {
        return [
            'id'                  => $m->id,
            'direction'           => $m->direction,
            'sender_type'         => $m->sender_type,
            'type'                => $m->message_type,
            'reply_to_message_id' => $m->reply_to_message_id,
            'content'             => $m->content,
            'attachments'         => $m->attachments_json ?? [],
            'sent_at'             => $m->sent_at?->toIso8601String(),
        ];
    }

    /**
     * CHỨC NĂNG: Mã hóa payload phản hồi sang chuỗi JSON UTF-8.
     * INPUT: array<string, mixed> $payload. OUTPUT: string JSON.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
