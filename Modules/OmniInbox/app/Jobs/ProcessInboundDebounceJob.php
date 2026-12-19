<?php

namespace Modules\OmniInbox\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\CoreAi\Exceptions\AiGatewayException;
use Modules\OmniInbox\Models\InboxConversation;
use Modules\OmniInbox\Services\ConversationAiOrchestrator;
use Modules\OmniInbox\Services\ConversationTypingStateService;
use Modules\OmniInbox\Services\OmniInboxConfigService;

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

    /** Cho phép gia hạn nhiều nhịp khi khách đang gõ (tối đa 120s) và `WithoutOverlapping::releaseAfter(5)`. */
    public int $tries = 45;

    public int $timeout = 180;

    private const MAX_GATEWAY_ATTEMPTS = 3;

    /**
     * CHỨC NĂNG: Khóa tuần tự theo từng `conversationId` để tại 1 thời điểm tối đa 1 worker
     * chạy AI cho 1 ô chat, đồng thời nhả lại queue sau 5s để worker phục vụ ô chat khác.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if (! app(OmniInboxConfigService::class)->singleWorkerPerConversation()) {
            return [];
        }

        return [
            (new WithoutOverlapping("omni_inbox:conv_ai:{$this->conversationId}"))
                ->releaseAfter(5)
                ->expireAfter(180),
        ];
    }

    /**
     * CHỨC NĂNG: Giới hạn thời gian sống tối đa của job trong hàng đợi tránh kẹt vô hạn.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(5);
    }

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
        // Thoát nhanh nếu đã có tin nhắn mới hơn thay thế debounce_token trước khi vào Orchestrator.
        $currentToken = InboxConversation::query()
            ->whereKey($this->conversationId)
            ->value('debounce_token');
        if ($currentToken !== null && (string) $currentToken !== $this->debounceToken) {
            return;
        }

        // Adaptive Debounce: khi khách vẫn đang gõ (xung typing Zalo còn sống), tự gia hạn chờ thêm 4s.
        if (! $this->analysisOnly) {
            $typingState = app(ConversationTypingStateService::class);
            $deferSeconds = $typingState->shouldDeferForTyping($this->conversationId);
            if ($deferSeconds !== null && $this->canReleaseForTyping()) {
                $this->release($deferSeconds);

                return;
            }
            $typingState->clearBurstTracker($this->conversationId);
        }

        try {
            $orchestrator->handleConversation(
                conversationId: $this->conversationId,
                expectedDebounceToken: $this->debounceToken,
                analysisOnly: $this->analysisOnly,
            );
        } catch (AiGatewayException $e) {
            $retryableCodes = ['provider_error', 'network', 'timeout', 'rate_limit', 'provider_timeout', 'rate_limited'];
            $isTransient = in_array($e->errorCode(), $retryableCodes, true);
            $gatewayAttempt = $this->incrementGatewayAttempt();

            if ($isTransient && $this->job !== null && $gatewayAttempt < self::MAX_GATEWAY_ATTEMPTS) {
                Log::warning('OmniInbox AI debounce transient failure, releasing job for retry', [
                    'conversation_id' => $this->conversationId,
                    'error_code'      => $e->errorCode(),
                    'attempt'         => $this->attempts(),
                    'gateway_attempt' => $gatewayAttempt,
                    'max_gateway'     => self::MAX_GATEWAY_ATTEMPTS,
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
                'gateway_attempt' => $gatewayAttempt,
                'message'         => $e->getMessage(),
            ]);
        }
    }

    /**
     * CHỨC NĂNG: Kiểm tra Job đang chạy trên queue bất đồng bộ thật (không phải `SyncJob`) để gọi `release()` an toàn.
     */
    protected function canReleaseForTyping(): bool
    {
        return $this->job !== null && ! ($this->job instanceof SyncJob);
    }

    /**
     * CHỨC NĂNG: Đếm riêng số lần lỗi AI Gateway của cặp `(conversationId, debounceToken)`
     * để tách biệt với số lần `WithoutOverlapping` nhả chờ khóa.
     */
    protected function incrementGatewayAttempt(): int
    {
        $key = "omni_inbox:debounce_gw_retry:{$this->conversationId}:{$this->debounceToken}";
        Cache::add($key, 0, now()->addMinutes(5));

        return (int) Cache::increment($key);
    }
}
