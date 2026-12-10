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
 *
 * Được dispatch với delay cấu hình bởi `ScheduleInboundAiDebounce` sau khi
 * `InboundMessageReceived` phát ra. Nếu khách gửi nhiều tin liên tiếp, chỉ
 * job mang `debounceToken` mới nhất mới thực thi ở `ConversationAiOrchestrator`.
 *
 * CÁC HÀM/METHOD TRONG FILE:
 * - __construct(int $conversationId, string $debounceToken): thiết lập queue & afterCommit.
 * - handle(ConversationAiOrchestrator $orchestrator): gọi orchestrator xử lý hội thoại.
 *
 * INPUT/OUTPUT CỦA CLASS (tổng thể):
 * - INPUT : `$conversationId` và `$debounceToken`.
 * - OUTPUT: void; side effect: chạy `ConversationAiOrchestrator` hoặc ghi warning log
 *           nếu `AiGatewayException` xảy ra để không làm sập webhook khi queue chạy `sync`.
 * =====================================================================
 */
class ProcessInboundDebounceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 180;

    /**
     * CHỨC NĂNG: Khởi tạo job debounce, chỉ chạy sau commit DB và đẩy vào queue AI.
     * INPUT: int $conversationId, string $debounceToken.
     * OUTPUT: instance job.
     */
    public function __construct(
        public readonly int $conversationId,
        public readonly string $debounceToken,
        public readonly bool $analysisOnly = false,
    ) {
        $this->afterCommit();
        $this->onQueue((string) config('omniinbox.queues.ai', 'ai-agent'));
    }

    /**
     * =====================================================================
     * CHỨC NĂNG: Thực thi xử lý hội thoại sau khoảng chờ debounce.
     * =====================================================================
     *
     * INPUT:
     * - $orchestrator: ConversationAiOrchestrator được Laravel container inject.
     *
     * OUTPUT:
     * - void.
     *
     * SIDE EFFECT:
     * - Tạo nháp AI hoặc tạo tin nhắn outbound + ghi log warning nếu thiếu AI Provider.
     * =====================================================================
     */
    public function handle(ConversationAiOrchestrator $orchestrator): void
    {
        try {
            $orchestrator->handleConversation(
                conversationId: $this->conversationId,
                expectedDebounceToken: $this->debounceToken,
                analysisOnly: $this->analysisOnly,
            );
        } catch (AiGatewayException $e) {
            $retryableCodes = ['provider_error', 'network', 'timeout', 'rate_limit', 'provider_timeout', 'rate_limited'];
            $isTransient = in_array($e->errorCode(), $retryableCodes, true);

            if ($isTransient && $this->job !== null && $this->attempts() < $this->tries) {
                Log::warning('OmniInbox AI debounce transient failure, releasing job for retry', [
                    'conversation_id' => $this->conversationId,
                    'error_code'      => $e->errorCode(),
                    'attempt'         => $this->attempts(),
                    'max_tries'       => $this->tries,
                    'message'         => $e->getMessage(),
                ]);

                $this->release(2);

                return;
            }

            // Không làm sập luồng webhook nếu hệ thống chưa cấu hình AI Provider/Model (đặc biệt khi QUEUE_CONNECTION=sync).
            Log::warning('OmniInbox AI debounce skipped due to AI gateway state', [
                'conversation_id' => $this->conversationId,
                'error_code'      => $e->errorCode(),
                'attempt'         => $this->attempts(),
                'message'         => $e->getMessage(),
            ]);
        }
    }
}
