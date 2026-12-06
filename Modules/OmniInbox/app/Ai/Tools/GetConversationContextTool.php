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
 */
class GetConversationContextTool implements StudioToolContract
{
    public const KEY = 'omni_inbox.get_conversation_context';

    public function key(): string
    {
        return self::KEY;
    }

    public function module(): string
    {
        return 'omniinbox';
    }

    public function label(): string
    {
        return 'Đọc ngữ cảnh hội thoại Inbox';
    }

    public function description(): string
    {
        return 'Đọc thông tin khách hàng (tên, SĐT, ghi chú), kênh chat, nhãn phân loại, context_json và N tin nhắn gần nhất của cuộc hội thoại OmniInbox.';
    }

    public function requiredPermission(): ?string
    {
        return null;
    }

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
     * @param  array<string, mixed>  $payload
     */
    protected function encodeJson(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
