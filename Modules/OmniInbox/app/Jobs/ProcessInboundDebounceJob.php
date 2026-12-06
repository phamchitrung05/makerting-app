<?php

namespace Modules\OmniInbox\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;

/**
 * =====================================================================
 * CHỨC NĂNG FILE: Job gom tin nhắn liên tiếp (Debounce 3-5s) trước khi
 * kích hoạt ConversationAiOrchestrator sinh nháp hoặc tự động trả lời.
 * =====================================================================
 */
class ProcessInboundDebounceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 180;

    public function __construct(
        public readonly int $conversationId,
        public readonly string $debounceToken,
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.queues.ai', 'ai-agent'));
    }

    public function handle(ConversationAiOrchestrator $orchestrator): void
    {
        try {
            $orchestrator->handleConversation(
                conversationId: $this->conversationId,
                expectedDebounceToken: $this->debounceToken,
            );
        } catch (AiGatewayException $e) {
            // Không làm sập luồng webhook nếu hệ thống chưa cấu hình AI Provider/Model (đặc biệt khi QUEUE_CONNECTION=sync).
            Log::warning('OmniInbox AI debounce skipped due to AI gateway state', [
                'conversation_id' => $this->conversationId,
                'error_code'      => $e->errorCode(),
                'message'         => $e->getMessage(),
            ]);
        }
    }
}
