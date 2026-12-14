<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Executive\ExecutiveZaloBridgeService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job xử lý tin nhắn của Chủ shop gửi cho Center Agent
 * qua Zalo (`ProcessExecutiveZaloJob`) chạy sau commit ở queue `inbox-ai`.
 * =====================================================================
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(int $conversationId, int $messageId): cấu hình queue `inbox-ai` và `afterCommit()`.
 * - handle(ExecutiveZaloBridgeService): tải hội thoại + tin nhắn và ủy quyền xử lý sang bridge.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$conversationId`, `$messageId` từ `InboundMessageIngestService`.
 * - OUTPUT: void (SIDE EFFECT: chạy Center Agent & gửi phản hồi ra Zalo).
 * =====================================================================
 */
class ProcessExecutiveZaloJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 90;

    /**
     * CHỨC NĂNG: Khởi tạo Job xử lý tin nhắn Center Agent sau khi DB commit.
     * INPUT: int $conversationId, int $messageId. OUTPUT: void.
     */
    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
    ) {
        $this->onQueue((string) config('omniinbox.queues.ai', 'inbox-ai'));
        $this->afterCommit();
    }

    /**
     * CHỨC NĂNG: Tải hội thoại Điều hành & tin nhắn kích hoạt rồi ủy quyền `ExecutiveZaloBridgeService`.
     * INPUT: ExecutiveZaloBridgeService $executiveBridge. OUTPUT: void.
     */
    public function handle(ExecutiveZaloBridgeService $executiveBridge): void
    {
        /** @var ?InboxConversation $conversation */
        $conversation = InboxConversation::query()
            ->with(['channel', 'contact'])
            ->find($this->conversationId);

        /** @var ?InboxMessage $message */
        $message = InboxMessage::query()->find($this->messageId);

        if ($conversation === null || $message === null || (int) $message->conversation_id !== (int) $conversation->id) {
            return;
        }

        $executiveBridge->handleMessage($conversation, $message);
    }
}
