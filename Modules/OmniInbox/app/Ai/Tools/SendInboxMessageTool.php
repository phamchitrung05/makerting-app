<?php

namespace Modules\OmniInbox\Ai\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Modules\Core\Contracts\AgentExecutionContextContract;
use Modules\Core\Contracts\HasToolMetadataContract;
use Modules\Core\Contracts\StudioToolContract;
use Modules\OmniInbox\Enums\ChannelStatus;
use Modules\OmniInbox\Enums\ConversationAiMode;
use Modules\OmniInbox\Enums\MessageDeliveryStatus;
use Modules\OmniInbox\Enums\MessageDirection;
use Modules\OmniInbox\Enums\MessageSenderType;
use Modules\OmniInbox\Enums\MessageType;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Jobs\SendOutboundMessageJob;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Stringable;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Tool `omni_inbox.send_message` cho phép Center Agent
 * gửi tin nhắn văn bản thay mặt Chủ shop tới 1 cuộc hội thoại khách hàng
 * cụ thể với chốt an toàn xác nhận 2 bước (`confirmed = true`).
 * =====================================================================
 *
 * Bảo vệ:
 * - Yêu cầu quyền Spatie `omni_inbox.manage`.
 * - Nếu `confirmed !== true`, KHÔNG gửi mà trả `confirmation_required` kèm
 *   preview tên khách, kênh và nguyên văn nội dung để Chủ shop xác nhận.
 * - Chặn gửi vào Phòng Train AI / Phòng Điều hành nội bộ.
 * - Chặn gửi trên kênh không ở trạng thái `active`.
 * - Chống gửi trùng cùng 1 nội dung trong vòng 60 giây.
 */
class SendInboxMessageTool implements StudioToolContract, HasToolMetadataContract
{
    public const KEY = 'omni_inbox.send_message';

    private const MAX_MESSAGE_CHARS = 2000;

    private const DUPLICATE_WINDOW_SECONDS = 60;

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
        return 'Gửi tin nhắn cho khách (xác nhận 2 bước)';
    }

    public function description(): string
    {
        return 'Gửi tin nhắn văn bản thay mặt Chủ shop vào một cuộc hội thoại khách hàng cụ thể (`conversation_id`). BẮT BUỘC gọi lần 1 với `confirmed=false` để lấy preview tên khách/kênh/nội dung và hỏi xác nhận của sếp; CHỈ truyền `confirmed=true` sau khi sếp đã đồng ý rõ ràng. Chặn gửi vào Phòng Train AI và Phòng Điều hành nội bộ.';
    }

    public function requiredPermission(): ?string
    {
        return 'omni_inbox.manage';
    }

    /** CHỨC NĂNG: Phân loại tool tích hợp kênh ngoài (`integration`). INPUT: không. OUTPUT: string. */
    public function toolType(): string
    {
        return HasToolMetadataContract::TYPE_INTEGRATION;
    }

    /** CHỨC NĂNG: Mức tác động gửi ra bên ngoài (`external`). INPUT: không. OUTPUT: string. */
    public function impactLevel(): string
    {
        return HasToolMetadataContract::IMPACT_EXTERNAL;
    }

    public function toSdkTool(AgentExecutionContextContract $context): Tool
    {
        $owner = $this;

        return new class($owner, $context) implements Tool
        {
            public function __construct(
                protected SendInboxMessageTool $owner,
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
                    'conversation_id' => $schema->integer()
                        ->min(1)
                        ->required()
                        ->description('ID cuộc hội thoại khách hàng cần gửi tin (tra từ `omni_inbox.search_messages` hoặc `studio.query_data`).'),
                    'content' => $schema->string()
                        ->required()
                        ->description('Nguyên văn nội dung tin nhắn sẽ gửi cho khách hàng (tối đa 2000 ký tự).'),
                    'confirmed' => $schema->boolean()
                        ->nullable()
                        ->description('false/null để xem trước & xin xác nhận của sếp. CHỈ đặt true sau khi sếp đã xác nhận rõ người nhận và nội dung.'),
                    'reply_to_message_id' => $schema->integer()
                        ->min(0)
                        ->nullable()
                        ->description('ID tin nhắn gốc muốn trích dẫn trả lời (phải thuộc cùng hội thoại). Để null hoặc 0 nếu gửi thường.'),
                ];
            }
        };
    }

    /**
     * @param  array<string, mixed>  $args
     */
    public function execute(array $args, AgentExecutionContextContract $context): string
    {
        $conversationId = isset($args['conversation_id']) && is_numeric($args['conversation_id'])
            ? (int) $args['conversation_id']
            : 0;
        $content = trim((string) ($args['content'] ?? ''));
        $confirmed = (bool) ($args['confirmed'] ?? false);
        $replyToId = isset($args['reply_to_message_id']) && is_numeric($args['reply_to_message_id']) && (int) $args['reply_to_message_id'] > 0
            ? (int) $args['reply_to_message_id']
            : null;

        if ($conversationId <= 0) {
            return $this->json([
                'ok'      => false,
                'error'   => 'invalid_conversation_id',
                'message' => 'Thiếu hoặc sai `conversation_id`.',
            ]);
        }

        if ($content === '') {
            return $this->json([
                'ok'      => false,
                'error'   => 'empty_content',
                'message' => 'Nội dung tin nhắn không được để trống.',
            ]);
        }

        if (mb_strlen($content, 'UTF-8') > self::MAX_MESSAGE_CHARS) {
            return $this->json([
                'ok'      => false,
                'error'   => 'content_too_long',
                'message' => 'Nội dung tin nhắn vượt quá ' . self::MAX_MESSAGE_CHARS . ' ký tự.',
            ]);
        }

        /** @var ?InboxConversation $conversation */
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->find($conversationId);

        if ($conversation === null) {
            return $this->json([
                'ok'      => false,
                'error'   => 'conversation_not_found',
                'message' => "Không tìm thấy cuộc hội thoại #{$conversationId}.",
            ]);
        }

        if ($conversation->is_training || $conversation->is_executive_room) {
            return $this->json([
                'ok'      => false,
                'error'   => 'internal_room_blocked',
                'message' => 'Không được gửi tin vào Phòng Train AI hoặc Phòng Điều hành nội bộ.',
            ]);
        }

        $channel = $conversation->channel;
        if ($channel === null || $channel->status !== ChannelStatus::Active->value) {
            return $this->json([
                'ok'      => false,
                'error'   => 'channel_not_active',
                'message' => 'Kênh kết nối của hội thoại này không ở trạng thái hoạt động, không thể gửi tin.',
            ]);
        }

        if ($replyToId !== null) {
            $existsInConv = InboxMessage::query()
                ->where('id', $replyToId)
                ->where('conversation_id', $conversation->id)
                ->exists();
            if (! $existsInConv) {
                return $this->json([
                    'ok'      => false,
                    'error'   => 'invalid_reply_to_message',
                    'message' => "Tin nhắn trích dẫn #{$replyToId} không thuộc hội thoại #{$conversation->id}.",
                ]);
            }
        }

        $customerName = trim((string) ($conversation->contact?->display_name ?? 'Khách hàng'));
        $preview = [
            'conversation_id'     => $conversation->id,
            'customer_name'       => $customerName,
            'channel_id'          => $channel->id,
            'channel_name'        => (string) $channel->name,
            'platform'            => (string) $channel->platform,
            'content'             => $content,
            'reply_to_message_id' => $replyToId,
        ];

        // Chốt an toàn 2 bước: chỉ thực gửi khi `confirmed = true`.
        if (! $confirmed) {
            return $this->json([
                'ok'      => true,
                'status'  => 'confirmation_required',
                'message' => 'Chưa gửi tin nhắn. Hãy báo rõ tên khách, kênh và nguyên văn nội dung để sếp xác nhận trước khi gọi lại với confirmed=true.',
                'preview' => $preview,
            ]);
        }

        // Chống gửi lặp cùng 1 nội dung trong 60 giây.
        $recentDuplicate = InboxMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', MessageDirection::Outbound->value)
            ->where('content', $content)
            ->where('created_at', '>=', now()->subSeconds(self::DUPLICATE_WINDOW_SECONDS))
            ->exists();

        if ($recentDuplicate) {
            return $this->json([
                'ok'      => false,
                'error'   => 'duplicate_message_blocked',
                'message' => 'Nội dung này vừa được gửi tới khách trong vòng 60 giây trước, đã chặn gửi trùng.',
                'preview' => $preview,
            ]);
        }

        $userId = $context->userId();
        $seenWatermark = app(ConversationSeenWatermarkService::class);

        try {
            $message = DB::transaction(function () use ($conversation, $channel, $userId, $content, $replyToId, $context, $seenWatermark): InboxMessage {
                $now = now();

                /** @var InboxMessage $msg */
                $msg = InboxMessage::query()->create([
                    'conversation_id'       => $conversation->id,
                    'direction'             => MessageDirection::Outbound->value,
                    'sender_type'           => MessageSenderType::Staff->value,
                    'sender_user_id'        => $userId,
                    'reply_to_message_id'   => $replyToId,
                    'message_type'          => MessageType::Text->value,
                    'content'               => $content,
                    'delivery_status'       => MessageDeliveryStatus::Pending->value,
                    'platform_payload_json' => array_filter([
                        'source'                  => 'center_agent',
                        'sent_by_user_id'         => $userId,
                        'context_conversation_id' => $context->conversationId(),
                    ], static fn ($v) => $v !== null),
                    'sent_at'               => $now,
                ]);

                $convUpdates = array_merge([
                    'unread_count'          => 0,
                    'needs_human_attention' => false,
                    'last_message_preview'  => Str::limit($content, 280),
                    'last_message_at'       => $now,
                ], $seenWatermark->staffMessageAttributes($conversation, $msg, $now));

                if ($conversation->ai_mode === ConversationAiMode::AiAuto->value) {
                    $convUpdates['ai_paused_until'] = $now->copy()->addMinutes($channel->humanPauseMinutes());
                }

                $conversation->forceFill($convUpdates)->save();

                SendOutboundMessageJob::dispatch($msg->id);

                return $msg->load('senderUser');
            });

            ConversationUpdated::dispatch($conversation, $message, 'staff_sent');

            return $this->json([
                'ok'              => true,
                'status'          => 'queued',
                'message_id'      => $message->id,
                'conversation_id' => $conversation->id,
                'customer_name'   => $customerName,
                'channel_name'    => (string) $channel->name,
                'delivery_status' => $message->delivery_status,
                'content'         => $content,
            ]);
        } catch (Throwable $e) {
            return $this->json([
                'ok'      => false,
                'error'   => 'send_failed',
                'message' => 'Không đưa được tin nhắn vào hàng đợi gửi đi: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function json(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{"ok":false}';
    }
}
