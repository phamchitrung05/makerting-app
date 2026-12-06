<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Models\InboxConversation;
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
class GetConversationContextTool implements StudioToolContract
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
        return 'Đọc thông tin khách hàng (tên, SĐT, ghi chú), kênh chat, nhãn phân loại, context_json và N tin nhắn gần nhất của cuộc hội thoại OmniInbox.';
    }

    /**
     * CHỨC NĂNG: Trả về quyền yêu cầu khi thực thi tool (mặc định null).
     * INPUT: không. OUTPUT: ?string.
     */
    public function requiredPermission(): ?string
    {
        return null;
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
                        ->max(50)
                        ->description('Số lượng tin nhắn gần nhất cần lấy.'),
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
        $limit = max(1, min(50, (int) ($args['limit'] ?? $defaultLimit)));

        $messages = $conversation->messages()
            ->reorder()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values()
            ->map(static fn ($m): array => [
                'id'          => $m->id,
                'direction'   => $m->direction,
                'sender_type' => $m->sender_type,
                'type'        => $m->message_type,
                'content'     => $m->content,
                'attachments' => $m->attachments_json ?? [],
                'sent_at'     => $m->sent_at?->toIso8601String(),
            ])->all();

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
                'tags'     => $conversation->tags->pluck('name')->values()->all(),
                'messages' => $messages,
            ],
        ]);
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
