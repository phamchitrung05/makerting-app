<?php

namespace Modules\OmniInbox\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Broadcast Event thuần đẩy payload OmniInbox xuống
 * WebSocket (Laravel Reverb) tức thời qua Private Channels.
 * =====================================================================
 *
 * Được phát từ `BroadcastOmniInboxRealtime` listener sau khi chuẩn hóa
 * payload bằng `InboxConversationResource` / `InboxMessageResource`.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `int $conversationId`, `string $eventName`, `array<string, mixed> $payload`.
 * - OUTPUT: Event phát trực tiếp lên `private-omni-inbox.inbox` và `private-omni-inbox.conversation.{id}`.
 * =====================================================================
 */
class InboxRealtimeBroadcast implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $conversationId,
        public readonly string $eventName,
        public readonly array $payload,
    ) {}

    /**
     * CHỨC NĂNG: Khai báo 2 Private Channel nhận sự kiện real-time (toàn bộ inbox & hội thoại cụ thể).
     * INPUT: không. OUTPUT: array<int, PrivateChannel>.
     *
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('omni-inbox.inbox'),
            new PrivateChannel('omni-inbox.conversation.' . $this->conversationId),
        ];
    }

    /**
     * CHỨC NĂNG: Trả về tên sự kiện chuẩn lắng nghe trên Laravel Echo (vd `.inbox.message.inbound`).
     * INPUT: không. OUTPUT: string.
     */
    public function broadcastAs(): string
    {
        return $this->eventName;
    }

    /**
     * CHỨC NĂNG: Trả về payload JSON đã chuẩn hóa cho frontend store.
     * INPUT: không. OUTPUT: array<string, mixed>.
     *
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }
}
