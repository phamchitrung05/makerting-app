<?php

namespace Modules\OmniInbox\Listeners;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Modules\OmniInbox\Events\ConversationEscalated;
use Modules\OmniInbox\Events\ConversationUpdated;
use Modules\OmniInbox\Events\InboundMessageReceived;
use Modules\OmniInbox\Events\InboxRealtimeBroadcast;
use Modules\OmniInbox\Events\OutboundMessageSent;
use Modules\OmniInbox\Http\Resources\InboxConversationResource;
use Modules\OmniInbox\Http\Resources\InboxMessageResource;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\ConversationGroupingService;
use Modules\OmniInbox\Services\ConversationSeenWatermarkService;
use Throwable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Listener chuyển đổi các Domain Event của OmniInbox thành
 * gói tin WebSocket (`InboxRealtimeBroadcast`) an toàn, không làm gián đoạn
 * webhook hay queue job nếu WebSocket server tạm ngưng.
 * =====================================================================
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `InboundMessageReceived | OutboundMessageSent | ConversationEscalated | ConversationUpdated`.
 * - OUTPUT: void; side effect: phát `InboxRealtimeBroadcast` qua Laravel Reverb.
 * =====================================================================
 */
class BroadcastOmniInboxRealtime
{
    /**
     * CHỨC NĂNG: Chuẩn hóa dữ liệu hội thoại/tin nhắn và phát sự kiện real-time an toàn.
     * INPUT: InboundMessageReceived|OutboundMessageSent|ConversationEscalated|ConversationUpdated $event.
     * OUTPUT: void.
     */
    public function handle(
        InboundMessageReceived|OutboundMessageSent|ConversationEscalated|ConversationUpdated $event,
    ): void {
        try {
            $conversation = $event->conversation->fresh(['channel', 'contact', 'tags']) ?? $event->conversation;
            $conversation->loadMissing(['channel', 'contact', 'tags']);
            app(ConversationGroupingService::class)->attachGroupMetadata($conversation);
            app(ConversationSeenWatermarkService::class)->attachUnseenCounts([$conversation]);

            $message = null;
            if ($event instanceof InboundMessageReceived || $event instanceof OutboundMessageSent) {
                $message = $event->message->fresh(['senderUser', 'replyToMessage']) ?? $event->message;
            } elseif ($event instanceof ConversationUpdated && $event->message !== null) {
                $message = $event->message->fresh(['senderUser', 'replyToMessage']) ?? $event->message;
            }

            $eventName = match (true) {
                $event instanceof InboundMessageReceived => 'inbox.message.inbound',
                $event instanceof OutboundMessageSent    => 'inbox.message.outbound',
                $event instanceof ConversationEscalated  => 'inbox.conversation.escalated',
                default                                  => 'inbox.conversation.updated',
            };

            $request = Request::create('/');
            $payload = [
                'event'        => $eventName,
                'conversation' => (new InboxConversationResource($conversation))->resolve($request),
                'message'      => $message instanceof InboxMessage
                    ? (new InboxMessageResource($message))->resolve($request)
                    : null,
                'stats'        => [
                    'unread_total'    => (int) InboxConversation::query()->nonTraining()->sum('unread_count'),
                    'attention_total' => (int) InboxConversation::query()->nonTraining()->where('needs_human_attention', true)->count(),
                ],
                'meta'         => $event instanceof ConversationEscalated
                    ? ['reason' => $event->reason, 'priority' => $event->priority]
                    : ($event instanceof ConversationUpdated ? ['reason' => $event->reason] : []),
            ];

            event(new InboxRealtimeBroadcast($conversation->id, $eventName, $payload));
        } catch (Throwable $e) {
            Log::warning('OmniInbox realtime broadcast failed', [
                'event_class'     => $event::class,
                'conversation_id' => $event->conversation->id,
                'error'           => $e->getMessage(),
            ]);
        }
    }
}
