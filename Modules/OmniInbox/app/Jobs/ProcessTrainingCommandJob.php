<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Models\InboxMessage;
use Modules\OmniInbox\Services\Training\TrainingRoomService;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job xử lý lệnh `/` và `@tag` Bot trong Phòng Train Zalo
 * (`ProcessTrainingCommandJob`) chạy sau commit ở queue `inbox-ai`.
 * =====================================================================
 */
class ProcessTrainingCommandJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 120;

    public function __construct(
        public readonly int $conversationId,
        public readonly int $messageId,
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.queues.ai', 'inbox-ai'));
    }

    /**
     * CHỨC NĂNG: Tải hội thoại Phòng Train & tin nhắn kích hoạt rồi ủy quyền `TrainingRoomService`.
     */
    public function handle(TrainingRoomService $trainingRoomService): void
    {
        $conversation = InboxConversation::query()->with(['channel', 'contact'])->find($this->conversationId);
        $message = InboxMessage::query()->find($this->messageId);

        if ($conversation === null || $message === null) {
            return;
        }

        $trainingRoomService->handleMessage($conversation, $message);
    }
}
